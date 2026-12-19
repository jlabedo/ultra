static record_status read_node(format_plan *plan, const unsigned char *p, size_t left,
                               bool exact, size_t *consumed, zval *out, format_scope scope);

static inline record_status read_child(binary_format *f, const unsigned char *p, size_t left,
                                     bool exact, size_t *used, zval *out, format_scope scope)
{
    return read_node(f->plan, p, left, exact, used, out, scope);
}

static record_status read_plan(format_plan *plan, const unsigned char *p, size_t left,
                               bool exact, size_t *consumed, zval *out)
{
    if (plan->unbound) {
        return INVALID;
    }
    return read_node(plan, p, left, exact, consumed, out, (format_scope){0});
}

/* The tag has already been consumed. Constants need no additional bytes. */
static zend_always_inline record_status read_case(format_plan *plan, zend_long tag,
    const unsigned char *p, size_t left, bool exact, size_t *used, zval *out, format_scope scope)
{
    zval *branch;
    ZEND_HASH_INDEX_FIND(plan->cases, (zend_ulong)tag, branch, unknown);
    if (Z_TYPE_P(branch) == IS_OBJECT) {
        return read_child(instance(Z_OBJ_P(branch)), p, left, exact, used, out, scope);
    }
    if (exact && left) {
        return INVALID;
    }
    ZVAL_COPY(out, branch);
    *used = 0;
    return COMPLETE;
unknown:
    return INVALID;
}

/* Resolve the element type once per collection. Each sibling inherits
 * the same recursion binding and enters at the same depth. */
static inline format_plan *item_plan(binary_format *item, format_scope scope)
{
    format_plan *plan = item->plan;
    if (plan->kind == SELF_REF) {
        return scope.root && scope.root->unbound == plan ? scope.root : NULL;
    }
    return plan;
}

static zend_always_inline record_status read_item(format_plan *plan, const unsigned char **p,
                                                  size_t *left, zval *out, format_scope scope)
{
    if (UNEXPECTED(!plan)) {
        return INVALID;
    }
    size_t used;
    record_status status;
    if (plan->kind == VARIANT && plan->prefix == 'C') {
        if (++scope.depth > MAX_FORMAT_DEPTH) {
            return INVALID;
        }
        if (!*left) {
            return INCOMPLETE;
        }
        unsigned char tag = *(*p)++;
        --*left;
        status = read_case(plan, tag, *p, *left, false, &used, out, scope);
    } else {
        status = read_node(plan, *p, *left, false, &used, out, scope);
    }
    if (status == COMPLETE) {
        *p += used;
        *left -= used;
    }
    return status;
}

static record_status read_map(format_plan *plan, const unsigned char **p, size_t *left,
                              zend_long n, zval *out, format_scope scope)
{
    array_init_size(out, MIN(n, 256));
    HashTable *result = Z_ARRVAL_P(out);
    format_plan *keys = item_plan(plan->items.key, scope);
    format_plan *values = item_plan(plan->items.value, scope);
    for (zend_long i = 0; i < n; ++i) {
        zval key, value;
        record_status status = read_item(keys, p, left, &key, scope);
        if (status != COMPLETE) {
            return status;
        }
        if (Z_TYPE(key) != IS_STRING && Z_TYPE(key) != IS_LONG) {
            zval_ptr_dtor(&key);
            return INVALID;
        }
        zend_ulong index;
        bool numeric = Z_TYPE(key) == IS_LONG;
        if (numeric) {
            index = Z_LVAL(key);
        } else {
            numeric = ZEND_HANDLE_NUMERIC(Z_STR(key), index);
        }
        /* Reserve the key before reading its value. Nested reads cannot
         * mutate this map, and failure releases the entire partial result. */
        zval placeholder;
        ZVAL_NULL(&placeholder);
        zval *entry = numeric ? zend_hash_index_add(result, index, &placeholder)
                              : zend_hash_add(result, Z_STR(key), &placeholder);
        zval_ptr_dtor(&key);
        if (!entry) {
            return INVALID;
        }
        status = read_item(values, p, left, &value, scope);
        if (status != COMPLETE) {
            return status;
        }
        ZVAL_COPY_VALUE(entry, &value);
    }
    return COMPLETE;
}

/* A flat record has one length encoding and one null policy. Each field
 * points directly at its scalar decoder, bypassing both child traversals. */
static zend_always_inline record_status read_flat_field(format_plan *length, unsigned width,
    format_plan *scalar, const unsigned char **p, size_t *left, zval *out)
{
    if (UNEXPECTED(*left < width)) {
        return INCOMPLETE;
    }
    zend_long n;
    if (UNEXPECTED(!read_integer(*p, length->prefix, &n))) {
        return INVALID;
    }
    *p += width;
    *left -= width;
    if (length->sized.nullable && n == length->sized.sentinel) {
        ZVAL_NULL(out);
        return COMPLETE;
    }
    if (UNEXPECTED(n < 0)) {
        return INVALID;
    }
    if (UNEXPECTED((size_t)n > *left)) {
        return INCOMPLETE;
    }
    const char *bytes = (const char *)*p;
    switch (scalar->kind) {
        case RAW_BYTES:
            ZVAL_STR(out, zend_string_init_fast(bytes, n));
            break;
        case TEXT_INT:
            if (UNEXPECTED(!decode_integer(bytes, n, out))) {
                return INVALID;
            }
            break;
        case TEXT_FLOAT:
            if (UNEXPECTED(!decode_float(bytes, n, out))) {
                return INVALID;
            }
            break;
        case VARIANT: {
            zval *v = n == 1 ? zend_hash_index_find(scalar->cases, **p) : NULL;
            if (UNEXPECTED(!v)) {
                return INVALID;
            }
            ZVAL_COPY(out, v);
            break;
        }
        default: return INVALID;
    }
    *p += n;
    *left -= n;
    return COMPLETE;
}

static record_status read_flat(format_plan *plan, const unsigned char **cursor, size_t *remaining, zval *out)
{
    const unsigned char *p = *cursor;
    size_t left = *remaining;
    member *fields = plan->record.fields;
    format_plan *length = fields[0].value->plan;
    unsigned width = prefix_width(length->prefix);
    uint32_t count = plan->record.count;
    array_init_size(out, count);
    HashTable *result = Z_ARRVAL_P(out);
    record_status status = COMPLETE;
    if (plan->record.packed) {
        zend_hash_real_init_packed(result);
        ZEND_HASH_FILL_PACKED(result) {
            for (uint32_t i = 0; i < count; ++i) {
                zval value;
                status = read_flat_field(length, width, fields[i].scalar, &p, &left, &value);
                if (UNEXPECTED(status != COMPLETE)) {
                    break;
                }
                ZEND_HASH_FILL_ADD(&value);
            }
        } ZEND_HASH_FILL_END();
    } else {
        for (uint32_t i = 0; i < count; ++i) {
            member *m = &fields[i];
            zval value;
            status = read_flat_field(length, width, m->scalar, &p, &left, &value);
            if (UNEXPECTED(status != COMPLETE)) {
                break;
            }
            if (m->key) {
                zend_hash_add_new(result, m->key, &value);
            } else {
                zend_hash_index_add_new(result, m->index, &value);
            }
        }
    }
    if (UNEXPECTED(status != COMPLETE)) {
        zval_ptr_dtor(out);
        ZVAL_UNDEF(out);
    } else {
        *cursor = p;
        *remaining = left;
    }
    return status;
}

/* A prefix bounds an inner read. Once the advertised bytes are present,
 * underflow inside that slice is malformed input, never a request for more. */
static record_status read_node(format_plan *plan, const unsigned char *p, size_t left,
                               bool exact, size_t *consumed, zval *out, format_scope scope)
{
    plan = enter_plan(plan, &scope);
    if (!plan) {
        return INVALID;
    }
    const unsigned char *start = p;
    zend_long number = 0;
    unsigned w = prefix_width(plan->prefix);
    if (w) {
        if (left < w) {
            return INCOMPLETE;
        }
        if (!read_integer(p, plan->prefix, &number)) {
            return INVALID;
        }
        p += w;
        left -= w;
    }
    switch (plan->kind) {
        case SELF_REF:
        case RECURSIVE:
            return INVALID; /* Resolved above. */
        case NUMBER:
            ZVAL_LONG(out, number);
            break;
        case FLOAT_VALUE: {
            unsigned n = float_width(plan->float_code);
            if (left < n) {
                return INCOMPLETE;
            }
            ZVAL_DOUBLE(out, read_float(p, plan->float_code));
            p += n;
            left -= n;
            break;
        }
        case VARIANT: {
            size_t used;
            record_status status = read_case(plan, number, p, left, exact, &used, out, scope);
            if (status != COMPLETE) {
                return status;
            }
            *consumed = w + used;
            return COMPLETE;
        }
        case RAW_BYTES: {
            size_t n = plan->needs_end ? left : (size_t)plan->size;
            if (n > left) {
                return INCOMPLETE;
            }
            ZVAL_STR(out, zend_string_init_fast((const char *)p, n));
            p += n;
            left -= n;
            break;
        }
        case TEXT_INT:
            if (!decode_integer((const char *)p, left, out)) {
                return INVALID;
            }
            p += left;
            left = 0;
            break;
        case TEXT_FLOAT:
            if (!decode_float((const char *)p, left, out)) {
                return INVALID;
            }
            p += left;
            left = 0;
            break;
        case LITERAL: {
            size_t n = ZSTR_LEN(plan->text);
            if (memcmp(p, ZSTR_VAL(plan->text), MIN(n, left))) {
                return INVALID;
            }
            if (left < n) {
                return INCOMPLETE;
            }
            ZVAL_STR_COPY(out, plan->text);
            p += n;
            left -= n;
            break;
        }
        case PREFIXED: {
            if (plan->sized.nullable && number == plan->sized.sentinel) {
                ZVAL_NULL(out);
                break;
            }
            if (number < 0 || (plan->sized.includes_prefix && number < w)) {
                return INVALID;
            }
            if (plan->sized.includes_prefix) {
                number -= w;
            }
            if ((size_t)number > left) {
                return INCOMPLETE;
            }
            size_t used;
            if (read_child(plan->sized.value, p, number, true, &used, out, scope) != COMPLETE) {
                return INVALID;
            }
            p += used;
            left -= used;
            break;
        }
        case MAP_ITEMS:
        case LIST_ITEMS: {
            zend_long n = w ? number : plan->items.count;
            if (n < 0 || n >= HT_MAX_SIZE) {
                return INVALID;
            }
            /* Repeated items always consume at least one byte. Never reserve
             * a wire-provided number of slots before seeing the elements. */
            bool map = plan->kind == MAP_ITEMS;
            if (map) {
                record_status status = read_map(plan, &p, &left, n, out, scope);
                if (status != COMPLETE) {
                    zval_ptr_dtor(out);
                    ZVAL_UNDEF(out);
                    return status;
                }
                break;
            }
            array_init_size(out, MIN(n, 256));
            if (!n) {
                break;
            }
            HashTable *result = Z_ARRVAL_P(out);
            zend_hash_real_init_packed(result);
            format_plan *item = item_plan(plan->items.value, scope);
            record_status status = COMPLETE;
            ZEND_HASH_FILL_PACKED(result) {
                for (uint32_t i = 0; i < n; ++i) {
                    zval value;
                    status = read_item(item, &p, &left, &value, scope);
                    if (status != COMPLETE) {
                        break;
                    }
                    ZEND_HASH_FILL_GROW();
                    ZEND_HASH_FILL_ADD(&value);
                }
            } ZEND_HASH_FILL_END();
            /* Publish the successful entries before releasing a partial list. */
            if (status != COMPLETE) {
                zval_ptr_dtor(out);
                ZVAL_UNDEF(out);
                return status;
            }
            break;
        }
        case RECORD: {
            uint32_t n = plan->record.count;
            if (w && number != n) {
                return INVALID;
            }
            /* Near the limit, let the general path count each visited node. */
            if (plan->record.flat && scope.depth + 2 <= MAX_FORMAT_DEPTH) {
                record_status status = read_flat(plan, &p, &left, out);
                if (status != COMPLETE) {
                    return status;
                }
                break;
            }
            array_init_size(out, n);
            HashTable *result = Z_ARRVAL_P(out);
            for (uint32_t i = 0; i < n; ++i) {
                member *m = &plan->record.fields[i];
                zval value;
                size_t used;
                record_status status = read_child(m->value, p, left, false, &used, &value, scope);
                if (status != COMPLETE) {
                    zval_ptr_dtor(out);
                    ZVAL_UNDEF(out);
                    return status;
                }
                if (m->key) {
                    zend_hash_add_new(result, m->key, &value);
                } else {
                    zend_hash_index_add_new(result, m->index, &value);
                }
                p += used;
                left -= used;
            }
            break;
        }
    }
    if (exact && left) {
        zval_ptr_dtor(out);
        ZVAL_UNDEF(out);
        return INVALID;
    }
    *consumed = (size_t)(p - start);
    return COMPLETE;
}
