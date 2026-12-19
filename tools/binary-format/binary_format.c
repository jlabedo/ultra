#include <php.h>
#include <Zend/zend_strtod.h>
#include <math.h>
#include <stdint.h>
#include <string.h>

#if SIZEOF_ZEND_LONG < 8
#error "binary_format needs 64-bit PHP integers"
#endif

static inline unsigned width(char format)
{
    switch (format) {
        case 'C':
            return 1;
        case 'v':
        case 'n':
            return 2;
        case 'V':
        case 'N':
            return 4;
        default:
            return 0;
    }
}

static inline uint32_t read_prefix(const unsigned char *p, char format)
{
    switch (format) {
        case 'C':
            return p[0];
        case 'n':
            return p[0] * 256u + p[1];
        case 'v':
            return p[1] * 256u + p[0];
        case 'N':
            return ((uint32_t)p[0] << 24) | (p[1] << 16) | (p[2] << 8) | p[3];
        default:
            return ((uint32_t)p[3] << 24) | (p[2] << 16) | (p[1] << 8) | p[0];
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_unpack_uint32_be, 0, 1, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, buffer, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, offset, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

PHP_FUNCTION(unpack_uint32_be)
{
    zend_string *buffer;
    zend_long offset = 0;

    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_STR(buffer)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(offset)
    ZEND_PARSE_PARAMETERS_END();

    if (UNEXPECTED(ZSTR_LEN(buffer) < 4 || (size_t)offset > ZSTR_LEN(buffer) - 4)) {
        zend_argument_value_error(2, "must point to four readable bytes in the buffer");
        RETURN_THROWS();
    }

    const unsigned char *p = (const unsigned char *)ZSTR_VAL(buffer) + offset;
    RETURN_LONG(read_prefix(p, 'N'));
}

static bool decode_integer(const char *p, size_t n, zval *out)
{
    bool neg = n && *p == '-';
    if (neg || (n && *p == '+')) {
        ++p;
        --n;
    }
    while (n > 1 && *p == '0') {
        ++p;
        --n;
    }
    if (UNEXPECTED(!n || n > 19)) {
        return false;
    }
    uint64_t v = 0;
    for (size_t i = 0; i < n; ++i) {
        unsigned digit = (unsigned char)p[i] - '0';
        if (UNEXPECTED(digit > 9)) {
            return false;
        }
        v = 10 * v + digit;
    }
    if (UNEXPECTED(v > INT64_MAX)) {
        if (!neg || v != (uint64_t)INT64_MAX + 1) {
            return false;
        }
        ZVAL_LONG(out, INT64_MIN);
    } else {
        ZVAL_LONG(out, neg ? -(zend_long)v : (zend_long)v);
    }
    return true;
}

static bool decode_float(const char *p, size_t n, zval *out)
{
    double v;
    if (n == 8 && !memcmp(p, "Infinity", 8)) {
        v = INFINITY;
    } else if (n == 9 && !memcmp(p, "-Infinity", 9)) {
        v = -INFINITY;
    } else if (n == 3 && !memcmp(p, "NaN", 3)) {
        v = NAN;
    } else {
        if (!n) {
            return false;
        }
        char tmp[64];
        char *buf = n < sizeof(tmp) ? tmp : emalloc(n + 1);
        memcpy(buf, p, n);
        buf[n] = 0;
        const char *end;
        v = zend_strtod(buf, &end);
        bool ok = end == buf + n;
        if (buf != tmp) {
            efree(buf);
        }
        if (!ok) {
            return false;
        }
    }
    ZVAL_DOUBLE(out, v);
    return true;
}

typedef enum { BYTES, DECIMAL, REAL, EQUAL, I16, I32, I64, U32, F32, F64 } encoding;

typedef struct {
    zend_string *key, *spec;
    zend_ulong index;
    encoding enc;
} field;

typedef struct {
    field *layout;
    uint32_t count;
    char length_format, count_format;
    zend_long sentinel;
    zend_object std;
} binary_format;

static zend_object_handlers handlers;

static inline binary_format *instance(zend_object *o)
{
    return (binary_format *)((char *)o - XtOffsetOf(binary_format, std));
}

static zend_object *create_format(zend_class_entry *ce)
{
    binary_format *f = zend_object_alloc(sizeof(*f), ce);
    zend_object_std_init(&f->std, ce);
    object_properties_init(&f->std, ce);
    return &f->std;
}

static void free_format(zend_object *o)
{
    binary_format *f = instance(o);
    for (uint32_t i = 0; i < f->count; i++) {
        field *item = f->layout + i;
        if (item->key) {
            zend_string_release(item->key);
        }
        zend_string_release(item->spec);
    }
    if (f->layout) {
        efree(f->layout);
    }
    zend_object_std_dtor(o);
}

ZEND_BEGIN_ARG_INFO_EX(ctor_args, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, fields, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, lengthFormat, IS_STRING, 0, "\"N\"")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, nullLength, IS_LONG, 1, "null")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, countFormat, IS_STRING, 1, "null")
ZEND_END_ARG_INFO()

PHP_METHOD(BinaryFormat, __construct)
{
    HashTable *fields;
    zend_string *lf = NULL, *cf = NULL;
    zend_long null_length = 0;
    bool no_null = true;
    ZEND_PARSE_PARAMETERS_START(1, 4)
        Z_PARAM_ARRAY_HT(fields)
        Z_PARAM_OPTIONAL
        Z_PARAM_STR(lf)
        Z_PARAM_LONG_OR_NULL(null_length, no_null)
        Z_PARAM_STR_OR_NULL(cf)
    ZEND_PARSE_PARAMETERS_END();
    binary_format *f = instance(Z_OBJ_P(ZEND_THIS));
    if (f->length_format || f->layout) {
        zend_throw_error(NULL, "Format already constructed");
        RETURN_THROWS();
    }
    char fmt = lf ? ZSTR_VAL(lf)[0] : 'N', cnt = cf ? ZSTR_VAL(cf)[0] : 0;
    if ((lf && (ZSTR_LEN(lf) != 1 || !width(fmt))) || (cf && (ZSTR_LEN(cf) != 1 || !width(cnt))) ||
        (!no_null && (zend_ulong)null_length >= (UINT64_C(1) << (8 * width(fmt))))) {
        zend_value_error("Invalid prefix format or null length");
        RETURN_THROWS();
    }
    f->count_format = cnt;
    f->sentinel = no_null ? -1 : null_length;
    /* Publish the format code only after compiling every field. */
    f->layout = safe_emalloc(zend_hash_num_elements(fields), sizeof(field), 0);
    zend_ulong index;
    zend_string *key;
    zval *z;
    ZEND_HASH_FOREACH_KEY_VAL(fields, index, key, z) {
        ZVAL_DEREF(z);
        if (Z_TYPE_P(z) != IS_STRING) {
            goto bad;
        }
        zend_string *s = Z_STR_P(z);
        encoding tag;
        if (zend_string_equals_literal(s, "string")) {
            tag = BYTES;
        } else if (zend_string_equals_literal(s, "int")) {
            tag = DECIMAL;
        } else if (zend_string_equals_literal(s, "float")) {
            tag = REAL;
        } else if (ZSTR_VAL(s)[0] == '=') {
            tag = EQUAL;
        } else if (zend_string_equals_literal(s, "int16_be")) {
            tag = I16;
        } else if (zend_string_equals_literal(s, "int32_be")) {
            tag = I32;
        } else if (zend_string_equals_literal(s, "uint32_be")) {
            tag = U32;
        } else if (zend_string_equals_literal(s, "int64_be")) {
            tag = I64;
        } else if (zend_string_equals_literal(s, "float32_be")) {
            tag = F32;
        } else if (zend_string_equals_literal(s, "float64_be")) {
            tag = F64;
        } else {
            goto bad;
        }
        f->layout[f->count++] = (field){key ? zend_string_copy(key) : NULL, zend_string_copy(s), index, tag};
    } ZEND_HASH_FOREACH_END();
    f->length_format = fmt;
    return;
bad:
    zend_value_error("Unknown field encoding");
    RETURN_THROWS();
}

static inline bool decode_field(field *item, const unsigned char *p, uint32_t n, zval *value)
{
    switch (item->enc) {
        case BYTES:
            ZVAL_STR(value, zend_string_init_fast((const char *)p, n));
            return true;
        case DECIMAL:
            return decode_integer((const char *)p, n, value);
        case REAL:
            return decode_float((const char *)p, n, value);
        case EQUAL:
            ZVAL_BOOL(value, n == ZSTR_LEN(item->spec) - 1 && !memcmp(p, ZSTR_VAL(item->spec) + 1, n));
            return true;
        case I16:
            if (n != 2) {
                return false;
            }
            ZVAL_LONG(value, (int16_t)read_prefix(p, 'n'));
            return true;
        case I32:
        case U32:
        case F32: {
            if (n != 4) {
                return false;
            }
            uint32_t x = read_prefix(p, 'N');
            if (item->enc == F32) {
                float v;
                memcpy(&v, &x, 4);
                ZVAL_DOUBLE(value, v);
            } else {
                ZVAL_LONG(value, item->enc == I32 ? (zend_long)(int32_t)x : (zend_long)x);
            }
            return true;
        }
        case I64:
        case F64: {
            if (n != 8) {
                return false;
            }
            uint64_t x = ((uint64_t)read_prefix(p, 'N') << 32) | read_prefix(p + 4, 'N');
            if (item->enc == F64) {
                double v;
                memcpy(&v, &x, 8);
                ZVAL_DOUBLE(value, v);
            } else {
                ZVAL_LONG(value, (int64_t)x);
            }
            return true;
        }
    }
    return false;
}

typedef enum { COMPLETE, INCOMPLETE, INVALID } record_status;

/* Only advance the caller after consuming a complete, validated record. */
static record_status read_record(binary_format *f, const unsigned char *start, size_t left,
                                 bool exact, size_t *consumed, zval *out)
{
    const unsigned char *p = start;
    unsigned w = width(f->length_format);
    if (!w) {
        return INVALID;
    }
    if (f->count_format) {
        unsigned h = width(f->count_format);
        if (left < h) {
            return INCOMPLETE;
        }
        if (read_prefix(p, f->count_format) != f->count) {
            return INVALID;
        }
        p += h;
        left -= h;
    }
    record_status status = INVALID;
    array_init_size(out, f->count);
    HashTable *result = Z_ARRVAL_P(out);
    for (uint32_t i = 0; i < f->count; i++) {
        if (UNEXPECTED(left < w)) {
            status = INCOMPLETE;
            goto bad;
        }
        field *item = f->layout + i;
        uint32_t n = read_prefix(p, f->length_format);
        p += w;
        left -= w;
        zval v;
        if (n == f->sentinel) {
            ZVAL_NULL(&v);
        } else {
            if (UNEXPECTED(n > left)) {
                status = INCOMPLETE;
                goto bad;
            }
            if (UNEXPECTED(!decode_field(item, p, n, &v))) {
                goto bad;
            }
            p += n;
            left -= n;
        }
        if (item->key) {
            zend_hash_add_new(result, item->key, &v);
        } else {
            zend_hash_index_add_new(result, item->index, &v);
        }
    }
    if (!exact || !left) {
        *consumed = (size_t)(p - start);
        return COMPLETE;
    }
bad:
    zval_ptr_dtor(out);
    ZVAL_UNDEF(out);
    return status;
}

static bool decode(binary_format *f, zend_string *s, zval *out)
{
    size_t consumed;
    return read_record(f, (const unsigned char *)ZSTR_VAL(s), ZSTR_LEN(s), true, &consumed, out) == COMPLETE;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(unpack_args, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, buffer, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(BinaryFormat, unpack)
{
    zend_string *s;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(s)
    ZEND_PARSE_PARAMETERS_END();
    if (!decode(instance(Z_OBJ_P(ZEND_THIS)), s, return_value)) {
        zend_value_error("Invalid record");
        RETURN_THROWS();
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(all_args, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, buffers, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, start, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

PHP_METHOD(BinaryFormat, unpackAll)
{
    HashTable *rows;
    zend_long start = 0;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_ARRAY_HT(rows)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(start)
    ZEND_PARSE_PARAMETERS_END();
    binary_format *f = instance(Z_OBJ_P(ZEND_THIS));
    uint32_t count = zend_hash_num_elements(rows);
    if (!f->length_format || !zend_array_is_list(rows) || (zend_ulong)start > count) {
        zend_value_error("Invalid format, list or offset");
        RETURN_THROWS();
    }
    array_init_size(return_value, count - start);
    for (uint32_t i = start; i < count; ++i) {
        zval *s = zend_hash_index_find(rows, i);
        zval v;
        ZVAL_DEREF(s);
        if (Z_TYPE_P(s) != IS_STRING || !decode(f, Z_STR_P(s), &v)) {
            zval_ptr_dtor(return_value);
            ZVAL_UNDEF(return_value);
            zend_value_error("Invalid record at index %u", i);
            RETURN_THROWS();
        }
        zend_hash_next_index_insert_new(Z_ARRVAL_P(return_value), &v);
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(many_args, 0, 2, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, buffer, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, limit, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, offset, IS_LONG, 0, "0")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, marker, IS_STRING, 0, "\"\"")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, sizeFormat, IS_STRING, 1, "null")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, sizeIncludes, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

PHP_METHOD(BinaryFormat, unpackMany)
{
    zend_string *buffer, *marker = NULL, *size_format = NULL;
    zend_long limit, offset = 0, included = 0;
    ZEND_PARSE_PARAMETERS_START(2, 6)
        Z_PARAM_STR(buffer)
        Z_PARAM_LONG(limit)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(offset)
        Z_PARAM_STR(marker)
        Z_PARAM_STR_OR_NULL(size_format)
        Z_PARAM_LONG(included)
    ZEND_PARSE_PARAMETERS_END();

    binary_format *f = instance(Z_OBJ_P(ZEND_THIS));
    size_t length = ZSTR_LEN(buffer);
    size_t prefix = marker ? ZSTR_LEN(marker) : 0;
    char fmt = size_format ? ZSTR_VAL(size_format)[0] : 0;
    unsigned w = width(fmt);
    if (!f->length_format || limit < 0 || (size_t)offset > length || included < 0 ||
        (size_format && (ZSTR_LEN(size_format) != 1 || !w)) || (!w && included) ||
        (!w && !prefix && !f->count && !f->count_format)) {
        zend_value_error("Invalid format, limit, offset or framing");
        RETURN_THROWS();
    }

    /* A large limit is an upper bound, not a request to allocate that many slots. */
    zval rows;
    array_init(&rows);
    const unsigned char *bytes = (const unsigned char *)ZSTR_VAL(buffer);
    while (limit-- > 0 && (size_t)offset < length) {
        const unsigned char *p = bytes + offset;
        size_t available = length - offset;
        if (available < prefix || (prefix && memcmp(p, ZSTR_VAL(marker), prefix))) {
            break;
        }
        available -= prefix;
        p += prefix;
        if (w) {
            if (available < w) {
                break;
            }
            zend_long payload = (zend_long)read_prefix(p, fmt) - included;
            if (payload < 0) {
                goto bad;
            }
            if ((size_t)payload > available - w) {
                break;
            }
            available = (size_t)payload;
            p += w;
        }
        size_t used;
        zval row;
        record_status status = read_record(f, p, available, w != 0, &used, &row);
        if (status == INCOMPLETE && !w) {
            break;
        }
        if (status != COMPLETE) {
            goto bad;
        }
        zend_hash_next_index_insert_new(Z_ARRVAL(rows), &row);
        offset += prefix + w + used;
    }
    array_init_size(return_value, 2);
    add_next_index_zval(return_value, &rows);
    add_next_index_long(return_value, offset);
    return;
bad:
    zval_ptr_dtor(&rows);
    zend_value_error("Invalid record at byte " ZEND_LONG_FMT, offset);
    RETURN_THROWS();
}

static const zend_function_entry methods[] = {
    PHP_ME(BinaryFormat, __construct, ctor_args, ZEND_ACC_PUBLIC)
    PHP_ME(BinaryFormat, unpack, unpack_args, ZEND_ACC_PUBLIC)
    PHP_ME(BinaryFormat, unpackAll, all_args, ZEND_ACC_PUBLIC)
    PHP_ME(BinaryFormat, unpackMany, many_args, ZEND_ACC_PUBLIC)
    PHP_FE_END
};

PHP_MINIT_FUNCTION(binary_format)
{
    (void)type;
    (void)module_number;
    zend_class_entry ce;
    INIT_CLASS_ENTRY(ce, "BinaryFormat", methods);
    zend_class_entry *cls = zend_register_internal_class(&ce);
    cls->ce_flags |= ZEND_ACC_FINAL | ZEND_ACC_NOT_SERIALIZABLE | ZEND_ACC_NO_DYNAMIC_PROPERTIES;
    cls->create_object = create_format;
    memcpy(&handlers, zend_get_std_object_handlers(), sizeof(handlers));
    handlers.offset = XtOffsetOf(binary_format, std);
    handlers.free_obj = free_format;
    handlers.clone_obj = NULL;
    cls->default_object_handlers = &handlers;
    return SUCCESS;
}

static const zend_function_entry functions[] = {
    PHP_FE(unpack_uint32_be, arginfo_unpack_uint32_be)
    PHP_FE_END
};
zend_module_entry binary_format_module_entry = {
    STANDARD_MODULE_HEADER,
    "binary_format",
    functions,
    PHP_MINIT(binary_format),
    NULL, NULL, NULL, NULL,
    "0.2.0", STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(binary_format)
