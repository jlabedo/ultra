#include <php.h>
#include <Zend/zend_strtod.h>
#include <Zend/zend_smart_str.h>
#include <Zend/zend_exceptions.h>
#include <ext/spl/spl_exceptions.h>
#include <float.h>
#include <math.h>
#include <stddef.h>
#include <stdint.h>
#include <string.h>

#if SIZEOF_ZEND_LONG < 8
#error "binary needs 64-bit PHP integers"
#endif

#include "numbers.h"

typedef struct {
    struct format_plan *plan;
    zend_object std;
} binary_format;

static zend_object_handlers handlers;

static inline binary_format *instance(zend_object *o)
{
    return (binary_format *)((char *)o - offsetof(binary_format, std));
}

static zend_object *create_format(zend_class_entry *ce)
{
    binary_format *f = zend_object_alloc(sizeof(*f), ce);
    zend_object_std_init(&f->std, ce);
    object_properties_init(&f->std, ce);
    return &f->std;
}

#include "plan.h"

static void free_format(zend_object *o)
{
    binary_format *f = instance(o);
    if (f->plan) {
        free_plan(f->plan);
    }
    zend_object_std_dtor(o);
}

typedef enum { COMPLETE, INCOMPLETE, INVALID } record_status;
static zend_class_entry *decode_exception, *incomplete_exception;

static void decode_error(record_status status, size_t offset, zend_long index)
{
    zend_class_entry *ce = status == INCOMPLETE ? incomplete_exception : decode_exception;
    const char *reason = status == INCOMPLETE ? "Incomplete input" : "Invalid input";
    zend_object *error = index >= 0
        ? zend_throw_exception_ex(ce, 0, "%s in buffer " ZEND_LONG_FMT, reason, index)
        : zend_throw_exception_ex(ce, 0, "%s at byte %zu", reason, offset);
    if (error) {
        zend_update_property_long(decode_exception, error, ZEND_STRL("offset"), offset);
        if (index >= 0) {
            zend_update_property_long(decode_exception, error, ZEND_STRL("index"), index);
        } else {
            zend_update_property_null(decode_exception, error, ZEND_STRL("index"));
        }
    }
}

static void error_property(const char *name, uint32_t mask)
{
    zend_string *key = zend_string_init(name, strlen(name), true);
    zval unset;
    ZVAL_UNDEF(&unset);
    zend_declare_typed_property(decode_exception, key, &unset, ZEND_ACC_PUBLIC | ZEND_ACC_READONLY,
        NULL, (zend_type)ZEND_TYPE_INIT_MASK(mask));
    zend_string_release(key);
}

#include "read_plan.h"
#include "pack.h"

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_read_uint32_be, 0, 1, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, buffer, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, offset, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

PHP_FUNCTION(read_uint32_be)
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
    RETURN_LONG(read32(p, false));
}

PHP_METHOD(Format, unpack)
{
    zend_string *buffer;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(buffer)
    ZEND_PARSE_PARAMETERS_END();
    size_t used;
    record_status status = read_plan(instance(Z_OBJ_P(ZEND_THIS))->plan,
        (const unsigned char *)ZSTR_VAL(buffer), ZSTR_LEN(buffer), true, &used, return_value);
    if (status != COMPLETE) {
        decode_error(status, 0, -1);
        RETURN_THROWS();
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(all_args, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, buffers, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, start, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

PHP_METHOD(Format, unpackAll)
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
    if (!zend_array_is_list(rows) || (zend_ulong)start > count) {
        zend_value_error("Expected a list and a valid starting index");
        RETURN_THROWS();
    }
    array_init_size(return_value, count - start);
    for (uint32_t i = start; i < count; ++i) {
        zval *s = zend_hash_index_find(rows, i);
        zval v;
        ZVAL_DEREF(s);
        size_t used;
        record_status status = Z_TYPE_P(s) == IS_STRING
            ? read_plan(f->plan, (const unsigned char *)Z_STRVAL_P(s), Z_STRLEN_P(s), true, &used, &v)
            : INVALID;
        if (status != COMPLETE) {
            zval_ptr_dtor(return_value);
            ZVAL_UNDEF(return_value);
            if (Z_TYPE_P(s) != IS_STRING) {
                zend_argument_type_error(1, "must contain strings, invalid index %u", i);
            } else {
                decode_error(status, 0, i);
            }
            RETURN_THROWS();
        }
        zend_hash_next_index_insert_new(Z_ARRVAL_P(return_value), &v);
    }
}

#include "format.h"
#include "reader.h"

PHP_MINIT_FUNCTION(binary)
{
    (void)type;
    (void)module_number;
    zend_class_entry ce;
    INIT_NS_CLASS_ENTRY(ce, "Binary", "DecodeException", NULL);
    decode_exception = zend_register_internal_class_ex(&ce, spl_ce_UnexpectedValueException);
    error_property("offset", MAY_BE_LONG);
    error_property("index", MAY_BE_LONG | MAY_BE_NULL);
    INIT_NS_CLASS_ENTRY(ce, "Binary", "IncompleteDataException", NULL);
    incomplete_exception = zend_register_internal_class_ex(&ce, decode_exception);
    memcpy(&handlers, zend_get_std_object_handlers(), sizeof(handlers));
    handlers.offset = offsetof(binary_format, std);
    handlers.free_obj = free_format;
    handlers.clone_obj = NULL;
    register_composite_format();
    register_reader();
    return SUCCESS;
}

static const zend_function_entry functions[] = {
    ZEND_NS_FE("Binary", read_uint32_be, arginfo_read_uint32_be)
    PHP_FE_END
};

zend_module_entry binary_module_entry = {
    STANDARD_MODULE_HEADER,
    "binary",
    functions,
    PHP_MINIT(binary),
    NULL, NULL, NULL, NULL,
    "0.3.0-dev", STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(binary)
