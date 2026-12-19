/* One public descriptor type. Only factories build the immutable graph. */
static zend_class_entry *composite_class;
static zend_object_handlers composite_handlers;

static inline format_plan *new_plan(zval *out, plan_kind kind)
{
    object_init_ex(out, composite_class);
    format_plan *p = ecalloc(1, sizeof(*p));
    instance(Z_OBJ_P(out))->plan = p;
    p->kind = kind;
    p->depth = 1;
    return p;
}

static inline unsigned depth_of(binary_format *f)
{
    return f->plan ? f->plan->depth : 1;
}

static bool merge_token(format_plan **token, binary_format *child)
{
    if (child->plan && child->plan->unbound) {
        if (*token && *token != child->plan->unbound) {
            zend_value_error("Cannot combine placeholders from different recursive definitions");
            return false;
        }
        *token = child->plan->unbound;
    }
    return true;
}

/* Every field consumes at least one byte. Only the first position of a
 * fixed-size container can reach the placeholder before consuming input. */
static bool starts_with_self(format_plan *p)
{
    while (p && !p->prefix) {
        switch (p->kind) {
            case SELF_REF: return true;
            case LIST_ITEMS: p = p->items.value->plan; break;
            case MAP_ITEMS: p = p->items.key->plan; break;
            case RECORD: p = p->record.fields[0].value->plan; break;
            default: return false;
        }
    }
    return false;
}

static char number_code(zend_object *o)
{
    format_plan *p = instance(o)->plan;
    return p && p->kind == NUMBER ? p->prefix : 0;
}

ZEND_BEGIN_ARG_INFO_EX(format_ctor, 0, 0, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(primitive_args, 0, 0, Binary\\Format, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(bytes_args, 0, 0, Binary\\Format, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, length, IS_LONG, 1, "null")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(literal_args, 0, 1, Binary\\Format, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(record_args, 0, 1, Binary\\Format, 0)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_OBJ_INFO_WITH_DEFAULT_VALUE(0, countPrefix, Binary\\Format, 1, "null")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(list_args, 0, 2, Binary\\Format, 0)
    ZEND_ARG_OBJ_INFO(0, item, Binary\\Format, 0)
    ZEND_ARG_OBJ_TYPE_MASK(0, count, Binary\\Format, MAY_BE_LONG, NULL)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(map_args, 0, 3, Binary\\Format, 0)
    ZEND_ARG_OBJ_INFO(0, key, Binary\\Format, 0)
    ZEND_ARG_OBJ_INFO(0, value, Binary\\Format, 0)
    ZEND_ARG_OBJ_TYPE_MASK(0, count, Binary\\Format, MAY_BE_LONG, NULL)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(recursive_args, 0, 1, Binary\\Format, 0)
    ZEND_ARG_TYPE_INFO(0, define, IS_CALLABLE, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(variant_args, 0, 2, Binary\\Format, 0)
    ZEND_ARG_OBJ_INFO(0, tag, Binary\\Format, 0)
    ZEND_ARG_TYPE_INFO(0, cases, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_INFO_EX(prefixed_args, 0, 2, Binary\\Format, 0)
    ZEND_ARG_OBJ_INFO(0, value, Binary\\Format, 0)
    ZEND_ARG_OBJ_INFO(0, length, Binary\\Format, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, nullLength, IS_LONG, 1, "null")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, includesPrefix, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

PHP_METHOD(Format, __construct)
{
    zend_throw_error(NULL, "Use a format factory");
}

#define NUMBER_FACTORY(name, code) \
    PHP_METHOD(Format, name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        new_plan(return_value, NUMBER)->prefix = code; \
    }

NUMBER_FACTORY(uint8, 'C')
NUMBER_FACTORY(uint16BE, 'n')
NUMBER_FACTORY(uint32BE, 'N')
NUMBER_FACTORY(uint64BE, 'J')
NUMBER_FACTORY(int8, 'c')
NUMBER_FACTORY(int16BE, 's')
NUMBER_FACTORY(int32BE, 'i')
NUMBER_FACTORY(int64BE, 'q')
NUMBER_FACTORY(uint16LE, 'v')
NUMBER_FACTORY(uint32LE, 'V')
NUMBER_FACTORY(uint64LE, 'P')
NUMBER_FACTORY(int16LE, 'h')
NUMBER_FACTORY(int32LE, 'l')
NUMBER_FACTORY(int64LE, 'j')
#undef NUMBER_FACTORY

#define FLOAT_FACTORY(name, code) \
    PHP_METHOD(Format, name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        new_plan(return_value, FLOAT_VALUE)->float_code = code; \
    }

FLOAT_FACTORY(float32BE, 'G')
FLOAT_FACTORY(float64BE, 'E')
FLOAT_FACTORY(float32LE, 'g')
FLOAT_FACTORY(float64LE, 'e')
#undef FLOAT_FACTORY

PHP_METHOD(Format, recursive)
{
    zend_fcall_info fci;
    zend_fcall_info_cache fcc;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_FUNC(fci, fcc)
    ZEND_PARSE_PARAMETERS_END();

    zval self, result;
    format_plan *token = new_plan(&self, SELF_REF);
    token->unbound = token;
    ZVAL_UNDEF(&result);
    fci.retval = &result;
    fci.param_count = 1;
    fci.params = &self;
    if (zend_call_function(&fci, &fcc) == FAILURE || EG(exception)) {
        zval_ptr_dtor(&result);
        zval_ptr_dtor(&self);
        if (!EG(exception)) {
            zend_value_error("Recursive definition failed");
        }
        RETURN_THROWS();
    }

    zval *z = &result;
    ZVAL_DEREF(z);
    binary_format *body = Z_TYPE_P(z) == IS_OBJECT && Z_OBJCE_P(z) == composite_class
        ? instance(Z_OBJ_P(z)) : NULL;
    if (!body || !body->plan || body->plan->unbound != token || body->plan->needs_end ||
        starts_with_self(body->plan) || depth_of(body) >= MAX_FORMAT_DEPTH) {
        zval_ptr_dtor(&result);
        zval_ptr_dtor(&self);
        zend_value_error("Expected a bounded format that consumes input before referring to itself");
        RETURN_THROWS();
    }
    format_plan *p = new_plan(return_value, RECURSIVE);
    p->depth = depth_of(body) + 1;
    p->body = body;
    GC_ADDREF(&body->std);
    zval_ptr_dtor(&result);
    zval_ptr_dtor(&self);
}

PHP_METHOD(Format, variant)
{
    zend_object *tag;
    HashTable *cases;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_OBJ_OF_CLASS(tag, composite_class)
        Z_PARAM_ARRAY_HT(cases)
    ZEND_PARSE_PARAMETERS_END();
    char code = number_code(tag);
    if (!code || !zend_hash_num_elements(cases)) {
        zend_value_error("Variant needs an integer tag and at least one case");
        RETURN_THROWS();
    }

    format_plan *p = new_plan(return_value, VARIANT);
    p->prefix = code;
    p->cases = zend_new_array(zend_hash_num_elements(cases));
    zend_string *key;
    zend_ulong index;
    zval *z;
    ZEND_HASH_FOREACH_KEY_VAL(cases, index, key, z) {
        if (key || !fits_prefix((zend_long)index, code)) {
            zend_argument_value_error(2, "must have integer keys that fit the tag");
            RETURN_THROWS();
        }
        ZVAL_DEREF(z);
        if (Z_TYPE_P(z) == IS_OBJECT && Z_OBJCE_P(z) == composite_class) {
            binary_format *child = instance(Z_OBJ_P(z));
            if (!merge_token(&p->unbound, child)) {
                RETURN_THROWS();
            }
            p->depth = MAX(p->depth, depth_of(child) + 1);
            if (p->depth > MAX_FORMAT_DEPTH) {
                zend_value_error("Format nesting too deep");
                RETURN_THROWS();
            }
            p->needs_end |= child->plan && child->plan->needs_end;
        } else if (Z_TYPE_P(z) == IS_ARRAY && !zend_hash_num_elements(Z_ARRVAL_P(z))) {
            /* A previously emptied array may retain its old next integer key. */
            zval empty;
            ZVAL_EMPTY_ARRAY(&empty);
            zend_hash_index_add_new(p->cases, index, &empty);
            continue;
        } else if (Z_TYPE_P(z) > IS_STRING) {
            zend_argument_value_error(2, "must contain formats, scalars, null or an empty array");
            RETURN_THROWS();
        }
        /* Snapshot each dereferenced case, including tag-only constants. */
        zval copy;
        ZVAL_COPY(&copy, z);
        zend_hash_index_add_new(p->cases, index, &copy);
    } ZEND_HASH_FOREACH_END();
}

PHP_METHOD(Format, bytes)
{
    zend_long n = 0;
    bool rest = true;
    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG_OR_NULL(n, rest)
    ZEND_PARSE_PARAMETERS_END();
    if (!rest && n <= 0) {
        zend_argument_value_error(1, "must be positive or null");
        RETURN_THROWS();
    }
    format_plan *p = new_plan(return_value, RAW_BYTES);
    p->needs_end = rest;
    p->size = n;
}

PHP_METHOD(Format, decimalInteger)
{
    ZEND_PARSE_PARAMETERS_NONE();
    new_plan(return_value, TEXT_INT)->needs_end = true;
}

PHP_METHOD(Format, decimalFloat)
{
    ZEND_PARSE_PARAMETERS_NONE();
    new_plan(return_value, TEXT_FLOAT)->needs_end = true;
}

PHP_METHOD(Format, literal)
{
    zend_string *value;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(value)
    ZEND_PARSE_PARAMETERS_END();
    if (!ZSTR_LEN(value)) {
        zend_argument_value_error(1, "must not be empty");
        RETURN_THROWS();
    }
    new_plan(return_value, LITERAL)->text = zend_string_copy(value);
}

PHP_METHOD(Format, lengthPrefixed)
{
    zend_object *value, *length;
    zend_long sentinel = 0;
    bool no_null = true, includes = false;
    ZEND_PARSE_PARAMETERS_START(2, 4)
        Z_PARAM_OBJ_OF_CLASS(value, composite_class)
        Z_PARAM_OBJ_OF_CLASS(length, composite_class)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG_OR_NULL(sentinel, no_null)
        Z_PARAM_BOOL(includes)
    ZEND_PARSE_PARAMETERS_END();
    char code = number_code(length);
    if (!code || (!no_null && !fits_prefix(sentinel, code))) {
        zend_value_error("Expected an integer length and a representable null marker");
        RETURN_THROWS();
    }
    if (depth_of(instance(value)) >= MAX_FORMAT_DEPTH) {
        zend_value_error("Format nesting too deep");
        RETURN_THROWS();
    }
    format_plan *p = new_plan(return_value, PREFIXED);
    p->depth = depth_of(instance(value)) + 1;
    p->prefix = code;
    p->sized.value = instance(value);
    merge_token(&p->unbound, p->sized.value);
    GC_ADDREF(value);
    p->sized.nullable = !no_null;
    p->sized.sentinel = sentinel;
    p->sized.includes_prefix = includes;
}

static void collection(INTERNAL_FUNCTION_PARAMETERS, bool map)
{
    zend_object *key = NULL, *value, *count = NULL;
    zend_long n = 0;
    int args = map ? 3 : 2;
    ZEND_PARSE_PARAMETERS_START(args, args)
        if (map) {
            Z_PARAM_OBJ_OF_CLASS(key, composite_class)
        }
        Z_PARAM_OBJ_OF_CLASS(value, composite_class)
        Z_PARAM_OBJ_OF_CLASS_OR_LONG(count, composite_class, n)
    ZEND_PARSE_PARAMETERS_END();

    char code = count ? number_code(count) : 0;
    if (count ? !code : (n < 1 || n >= HT_MAX_SIZE)) {
        zend_argument_value_error(args, "must be a positive array size or an integer format");
        RETURN_THROWS();
    }
    binary_format *k = key ? instance(key) : NULL, *v = instance(value);
    if ((k && k->plan && k->plan->needs_end) || (v->plan && v->plan->needs_end)) {
        zend_value_error("Collection elements must have a known boundary");
        RETURN_THROWS();
    }
    unsigned depth = MAX(k ? depth_of(k) : 0, depth_of(v)) + 1;
    if (depth > MAX_FORMAT_DEPTH) {
        zend_value_error("Format nesting too deep");
        RETURN_THROWS();
    }
    format_plan *token = NULL;
    merge_token(&token, v);
    if (k && !merge_token(&token, k)) {
        RETURN_THROWS();
    }
    format_plan *p = new_plan(return_value, map ? MAP_ITEMS : LIST_ITEMS);
    p->depth = depth;
    p->unbound = token;
    p->prefix = code;
    p->items.count = n;
    p->items.key = k;
    p->items.value = v;
    if (key) {
        GC_ADDREF(key);
    }
    GC_ADDREF(value);
}

PHP_METHOD(Format, listOf)
{
    collection(INTERNAL_FUNCTION_PARAM_PASSTHRU, false);
}

PHP_METHOD(Format, mapOf)
{
    collection(INTERNAL_FUNCTION_PARAM_PASSTHRU, true);
}

/* Keep the declaration for packing and depth accounting. A uniform record
 * can skip recursive dispatch while reading bounded scalar payloads. */
static bool can_flatten(format_plan *p, format_plan *first)
{
    if (p->kind != PREFIXED || p->sized.includes_prefix) {
        return false;
    }
    format_plan *inner = p->sized.value->plan;
    bool bytes = inner->kind == RAW_BYTES && inner->needs_end;
    bool constants = inner->kind == VARIANT && inner->prefix == 'C' && inner->depth == 1;
    if (!bytes && !constants && inner->kind != TEXT_INT && inner->kind != TEXT_FLOAT) {
        return false;
    }
    return !first || (first->prefix == p->prefix && first->sized.nullable == p->sized.nullable &&
        first->sized.sentinel == p->sized.sentinel);
}

PHP_METHOD(Format, record)
{
    HashTable *fields;
    zend_object *count = NULL;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_ARRAY_HT(fields)
        Z_PARAM_OPTIONAL
        Z_PARAM_OBJ_OF_CLASS_OR_NULL(count, composite_class)
    ZEND_PARSE_PARAMETERS_END();
    char code = count ? number_code(count) : 0;
    uint32_t n = zend_hash_num_elements(fields);
    if (count ? (!code || !fits_prefix(n, code)) : !n) {
        zend_value_error("Record needs fields or a count prefix that fits the field count");
        RETURN_THROWS();
    }
    unsigned depth = 1;
    bool rest = false, flat = n != 0;
    format_plan *first = NULL, *token = NULL;
    zval *z;
    ZEND_HASH_FOREACH_VAL(fields, z) {
        ZVAL_DEREF(z);
        if (Z_TYPE_P(z) != IS_OBJECT || Z_OBJCE_P(z) != composite_class || rest) {
            zend_value_error("Expected formats with a known boundary before the last field");
            RETURN_THROWS();
        }
        binary_format *child = instance(Z_OBJ_P(z));
        if (!merge_token(&token, child)) {
            RETURN_THROWS();
        }
        depth = MAX(depth, depth_of(child) + 1);
        rest = child->plan && child->plan->needs_end;
        flat = flat && can_flatten(child->plan, first);
        if (!first) {
            first = child->plan;
        }
    } ZEND_HASH_FOREACH_END();
    if (depth > MAX_FORMAT_DEPTH) {
        zend_value_error("Format nesting too deep");
        RETURN_THROWS();
    }
#ifdef BINARY_DISABLE_FLATTEN
    flat = false; /* Benchmark control for the same declaration. */
#endif
    format_plan *p = new_plan(return_value, RECORD);
    p->prefix = code;
    p->needs_end = rest;
    p->unbound = token;
    p->depth = depth;
    p->record.flat = flat;
    p->record.packed = flat && zend_array_is_list(fields);
    p->record.fields = safe_emalloc(n, sizeof(member), 0);
    zend_string *key;
    zend_ulong index;
    ZEND_HASH_FOREACH_KEY_VAL(fields, index, key, z) {
        ZVAL_DEREF(z);
        member *m = &p->record.fields[p->record.count++];
        m->key = key ? zend_string_copy(key) : NULL;
        m->index = index;
        m->value = instance(Z_OBJ_P(z));
        m->scalar = flat ? m->value->plan->sized.value->plan : NULL;
        GC_ADDREF(Z_OBJ_P(z));
    } ZEND_HASH_FOREACH_END();
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(value_args, 0, 1, IS_MIXED, 0)
    ZEND_ARG_TYPE_INFO(0, buffer, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(pack_args, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_MIXED, 0)
ZEND_END_ARG_INFO()

#define FACTORY(name, args) PHP_ME(Format, name, args, ZEND_ACC_PUBLIC | ZEND_ACC_STATIC)
static const zend_function_entry composite_methods[] = {
    PHP_ME(Format, __construct, format_ctor, ZEND_ACC_PRIVATE)
    FACTORY(uint8, primitive_args)
    FACTORY(uint16BE, primitive_args)
    FACTORY(uint32BE, primitive_args)
    FACTORY(uint64BE, primitive_args)
    FACTORY(int8, primitive_args)
    FACTORY(int16BE, primitive_args)
    FACTORY(int32BE, primitive_args)
    FACTORY(int64BE, primitive_args)
    FACTORY(float32BE, primitive_args)
    FACTORY(float64BE, primitive_args)
    FACTORY(uint16LE, primitive_args)
    FACTORY(uint32LE, primitive_args)
    FACTORY(uint64LE, primitive_args)
    FACTORY(int16LE, primitive_args)
    FACTORY(int32LE, primitive_args)
    FACTORY(int64LE, primitive_args)
    FACTORY(float32LE, primitive_args)
    FACTORY(float64LE, primitive_args)
    FACTORY(variant, variant_args)
    FACTORY(bytes, bytes_args)
    FACTORY(decimalInteger, primitive_args)
    FACTORY(decimalFloat, primitive_args)
    FACTORY(literal, literal_args)
    FACTORY(record, record_args)
    FACTORY(listOf, list_args)
    FACTORY(mapOf, map_args)
    FACTORY(recursive, recursive_args)
    FACTORY(lengthPrefixed, prefixed_args)
    PHP_ME(Format, pack, pack_args, ZEND_ACC_PUBLIC)
    PHP_ME(Format, unpack, value_args, ZEND_ACC_PUBLIC)
    PHP_ME(Format, unpackAll, all_args, ZEND_ACC_PUBLIC)
    PHP_FE_END
};
#undef FACTORY

static void register_composite_format(void)
{
    zend_class_entry ce;
    INIT_NS_CLASS_ENTRY(ce, "Binary", "Format", composite_methods);
    composite_class = zend_register_internal_class(&ce);
    composite_class->ce_flags |= ZEND_ACC_FINAL | ZEND_ACC_NOT_SERIALIZABLE | ZEND_ACC_NO_DYNAMIC_PROPERTIES;
    composite_class->create_object = create_format;
    memcpy(&composite_handlers, &handlers, sizeof(handlers));
    composite_handlers.compare = zend_objects_not_comparable;
    composite_class->default_object_handlers = &composite_handlers;
}
