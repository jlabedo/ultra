/* The output belongs to the call. Backfill size prefixes by offset because
 * growing a smart_str can move its underlying allocation. */
static inline void write_bits(unsigned char *dst, uint64_t bits, unsigned width, bool le)
{
    for (unsigned i = 0; i < width; ++i) {
        dst[le ? i : width - 1 - i] = (unsigned char)(bits >> (8 * i));
    }
}

static bool pack_number(smart_str *buf, char code, zend_long value)
{
    if (!fits_prefix(value, code)) {
        return false;
    }
    unsigned w = prefix_width(code);
    write_bits((unsigned char *)smart_str_extend(buf, w), (uint64_t)value, w, little_endian(code));
    return true;
}

static bool pack_node(format_plan *p, zval *value, smart_str *buf, format_scope scope);

/* A tag is lost on decode. Constants with a unique tag can be inverted
 * directly. For a payload the caller selects the wire encoding explicitly. */
static bool pack_variant(format_plan *p, zval *v, smart_str *buf, format_scope scope)
{
    if (Z_TYPE_P(v) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(v)) == 2 &&
        zend_array_is_list(Z_ARRVAL_P(v))) {
        zval *tag = zend_hash_index_find_deref(Z_ARRVAL_P(v), 0);
        if (Z_TYPE_P(tag) != IS_LONG) {
            return false;
        }
        zval *branch = zend_hash_index_find(p->cases, Z_LVAL_P(tag));
        if (!branch || !pack_number(buf, p->prefix, Z_LVAL_P(tag))) {
            return false;
        }
        zval *payload = zend_hash_index_find_deref(Z_ARRVAL_P(v), 1);
        return Z_TYPE_P(branch) == IS_OBJECT
            ? pack_node(instance(Z_OBJ_P(branch))->plan, payload, buf, scope)
            : fast_is_identical_function(branch, payload);
    }
    bool found = false;
    zend_ulong tag, selected = 0;
    zval *branch;
    ZEND_HASH_FOREACH_NUM_KEY_VAL(p->cases, tag, branch) {
        if (Z_TYPE_P(branch) != IS_OBJECT && fast_is_identical_function(branch, v)) {
            if (found) {
                return false;
            }
            found = true;
            selected = tag;
        }
    } ZEND_HASH_FOREACH_END();
    return found && pack_number(buf, p->prefix, (zend_long)selected);
}

static bool pack_node(format_plan *p, zval *v, smart_str *buf, format_scope scope)
{
    p = enter_plan(p, &scope);
    if (!p) {
        return false;
    }
    ZVAL_DEREF(v);
    switch (p->kind) {
        case NUMBER:
            return Z_TYPE_P(v) == IS_LONG && pack_number(buf, p->prefix, Z_LVAL_P(v));
        case FLOAT_VALUE: {
            if (Z_TYPE_P(v) != IS_DOUBLE) {
                return false;
            }
            unsigned w = float_width(p->float_code);
            double d = Z_DVAL_P(v);
            uint64_t bits;
            if (w == 4) {
                if (isfinite(d) && fabs(d) > FLT_MAX) {
                    return false;
                }
                float f = (float)d;
                uint32_t raw;
                memcpy(&raw, &f, sizeof(raw));
                bits = raw;
            } else {
                memcpy(&bits, &d, sizeof(bits));
            }
            write_bits((unsigned char *)smart_str_extend(buf, w), bits, w, little_endian(p->float_code));
            return true;
        }
        case RAW_BYTES:
            if (Z_TYPE_P(v) != IS_STRING || (!p->needs_end && Z_STRLEN_P(v) != (size_t)p->size)) {
                return false;
            }
            smart_str_append(buf, Z_STR_P(v));
            return true;
        case LITERAL:
            if (Z_TYPE_P(v) != IS_STRING || !zend_string_equals(p->text, Z_STR_P(v))) {
                return false;
            }
            smart_str_append(buf, p->text);
            return true;
        case TEXT_INT:
            if (Z_TYPE_P(v) != IS_LONG) {
                return false;
            }
            smart_str_append_long(buf, Z_LVAL_P(v));
            return true;
        case TEXT_FLOAT: {
            if (Z_TYPE_P(v) != IS_DOUBLE) {
                return false;
            }
            char text[64];
            double d = Z_DVAL_P(v);
            const char *s = isnan(d) ? "NaN" : isinf(d) ? (d < 0 ? "-Infinity" : "Infinity")
                : zend_gcvt(d, -1, '.', 'e', text);
            smart_str_appends(buf, s);
            return true;
        }
        case PREFIXED: {
            if (p->sized.nullable && Z_TYPE_P(v) == IS_NULL) {
                return pack_number(buf, p->prefix, p->sized.sentinel);
            }
            size_t start = smart_str_get_len(buf);
            unsigned w = prefix_width(p->prefix);
            smart_str_extend(buf, w);
            if (!pack_node(p->sized.value->plan, v, buf, scope)) {
                return false;
            }
            zend_long n = smart_str_get_len(buf) - start - (p->sized.includes_prefix ? 0 : w);
            if (!fits_prefix(n, p->prefix) || (p->sized.nullable && n == p->sized.sentinel)) {
                return false;
            }
            write_bits((unsigned char *)ZSTR_VAL(buf->s) + start, n, w, little_endian(p->prefix));
            return true;
        }
        case VARIANT:
            return pack_variant(p, v, buf, scope);
        case RECORD: {
            if (Z_TYPE_P(v) != IS_ARRAY || zend_hash_num_elements(Z_ARRVAL_P(v)) != p->record.count) {
                return false;
            }
            if (p->prefix && !pack_number(buf, p->prefix, p->record.count)) {
                return false;
            }
            for (uint32_t i = 0; i < p->record.count; ++i) {
                member *m = &p->record.fields[i];
                zval *item = m->key ? zend_hash_find(Z_ARRVAL_P(v), m->key)
                                    : zend_hash_index_find(Z_ARRVAL_P(v), m->index);
                if (!item || !pack_node(m->value->plan, item, buf, scope)) {
                    return false;
                }
            }
            return true;
        }
        case LIST_ITEMS:
        case MAP_ITEMS: {
            if (Z_TYPE_P(v) != IS_ARRAY || (p->kind == LIST_ITEMS && !zend_array_is_list(Z_ARRVAL_P(v)))) {
                return false;
            }
            zend_long count = zend_hash_num_elements(Z_ARRVAL_P(v));
            if (p->prefix ? !pack_number(buf, p->prefix, count) : count != p->items.count) {
                return false;
            }
            zend_ulong index;
            zend_string *key;
            zval *item;
            ZEND_HASH_FOREACH_KEY_VAL(Z_ARRVAL_P(v), index, key, item) {
                if (p->kind == MAP_ITEMS) {
                    zval k;
                    format_plan *key_type = p->items.key->plan;
                    while (key_type->kind == PREFIXED) {
                        key_type = key_type->sized.value->plan;
                    }
                    /* PHP canonicalizes keys like "42" to integers on insertion. */
                    if (key) {
                        ZVAL_STR_COPY(&k, key);
                    } else if (key_type->kind == RAW_BYTES || key_type->kind == LITERAL) {
                        ZVAL_STR(&k, zend_long_to_str((zend_long)index));
                    } else {
                        ZVAL_LONG(&k, (zend_long)index);
                    }
                    bool ok = pack_node(p->items.key->plan, &k, buf, scope);
                    zval_ptr_dtor(&k);
                    if (!ok) {
                        return false;
                    }
                }
                if (!pack_node(p->items.value->plan, item, buf, scope)) {
                    return false;
                }
            } ZEND_HASH_FOREACH_END();
            return true;
        }
        default:
            return false;
    }
}

PHP_METHOD(Format, pack)
{
    zval *value;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_ZVAL(value)
    ZEND_PARSE_PARAMETERS_END();
    format_plan *p = instance(Z_OBJ_P(ZEND_THIS))->plan;
    smart_str buf = {0};
    if (p->unbound || !pack_node(p, value, &buf, (format_scope){0})) {
        smart_str_free(&buf);
        zend_value_error("Value does not fit the format or needs an explicit variant tag");
        RETURN_THROWS();
    }
    RETURN_STR(smart_str_extract(&buf));
}
