typedef struct {
    zend_string *buffer;
    size_t position;
    zend_object std;
} binary_reader;

static zend_object_handlers reader_handlers;

static inline binary_reader *reader_instance(zend_object *o)
{
    return (binary_reader *)((char *)o - offsetof(binary_reader, std));
}

static zend_object *create_reader(zend_class_entry *ce)
{
    binary_reader *r = zend_object_alloc(sizeof(*r), ce);
    zend_object_std_init(&r->std, ce);
    object_properties_init(&r->std, ce);
    return &r->std;
}

static void free_reader(zend_object *o)
{
    binary_reader *r = reader_instance(o);
    if (r->buffer) {
        zend_string_release(r->buffer);
    }
    zend_object_std_dtor(o);
}

ZEND_BEGIN_ARG_INFO_EX(reader_ctor, 0, 0, 1)
    ZEND_ARG_TYPE_INFO(0, buffer, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, offset, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

PHP_METHOD(Reader, __construct)
{
    zend_string *buffer;
    zend_long offset = 0;
    ZEND_PARSE_PARAMETERS_START(1, 2)
        Z_PARAM_STR(buffer)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(offset)
    ZEND_PARSE_PARAMETERS_END();
    binary_reader *r = reader_instance(Z_OBJ_P(ZEND_THIS));
    if (r->buffer || (size_t)offset > ZSTR_LEN(buffer)) {
        zend_value_error("Invalid reader initialization");
        RETURN_THROWS();
    }
    r->buffer = zend_string_copy(buffer);
    r->position = offset;
}

static inline const unsigned char *take(binary_reader *r, size_t size)
{
    if (UNEXPECTED(!r->buffer || size > ZSTR_LEN(r->buffer) - r->position)) {
        decode_error(INCOMPLETE, r->position, -1);
        return NULL;
    }
    const unsigned char *p = (const unsigned char *)ZSTR_VAL(r->buffer) + r->position;
    r->position += size;
    return p;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reader_integer, 0, 0, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reader_float, 0, 0, IS_DOUBLE, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Reader, remaining)
{
    ZEND_PARSE_PARAMETERS_NONE();
    binary_reader *r = reader_instance(Z_OBJ_P(ZEND_THIS));
    RETURN_LONG(r->buffer ? ZSTR_LEN(r->buffer) - r->position : 0);
}

#define READER_INT(name, code) \
    PHP_METHOD(Reader, name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        binary_reader *r = reader_instance(Z_OBJ_P(ZEND_THIS)); \
        const unsigned char *p = take(r, prefix_width(code)); \
        if (!p) { RETURN_THROWS(); } \
        zend_long value; \
        if (!read_integer(p, code, &value)) { \
            r->position -= prefix_width(code); \
            decode_error(INVALID, r->position, -1); \
            RETURN_THROWS(); \
        } \
        RETURN_LONG(value); \
    }

#define READER_FLOAT(name, code) \
    PHP_METHOD(Reader, name) { \
        ZEND_PARSE_PARAMETERS_NONE(); \
        const unsigned char *p = take(reader_instance(Z_OBJ_P(ZEND_THIS)), float_width(code)); \
        if (!p) { RETURN_THROWS(); } \
        RETURN_DOUBLE(read_float(p, code)); \
    }

READER_INT(readUInt8, 'C')
READER_INT(readInt8, 'c')
READER_INT(readUInt16BE, 'n')
READER_INT(readUInt32BE, 'N')
READER_INT(readUInt64BE, 'J')
READER_INT(readInt16BE, 's')
READER_INT(readInt32BE, 'i')
READER_INT(readInt64BE, 'q')
READER_INT(readUInt16LE, 'v')
READER_INT(readUInt32LE, 'V')
READER_INT(readUInt64LE, 'P')
READER_INT(readInt16LE, 'h')
READER_INT(readInt32LE, 'l')
READER_INT(readInt64LE, 'j')
READER_FLOAT(readFloat32BE, 'G')
READER_FLOAT(readFloat64BE, 'E')
READER_FLOAT(readFloat32LE, 'g')
READER_FLOAT(readFloat64LE, 'e')
#undef READER_INT
#undef READER_FLOAT

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reader_bytes, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, length, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Reader, readBytes)
{
    zend_long length;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(length)
    ZEND_PARSE_PARAMETERS_END();
    if (length < 0) {
        zend_argument_value_error(1, "must be non-negative");
        RETURN_THROWS();
    }
    const unsigned char *p = take(reader_instance(Z_OBJ_P(ZEND_THIS)), (size_t)length);
    if (!p) {
        RETURN_THROWS();
    }
    RETURN_STR(zend_string_init_fast((const char *)p, length));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(reader_format, 0, 1, IS_MIXED, 0)
    ZEND_ARG_OBJ_INFO(0, format, Binary\\Format, 0)
ZEND_END_ARG_INFO()

PHP_METHOD(Reader, read)
{
    zend_object *format;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_OBJ_OF_CLASS(format, composite_class)
    ZEND_PARSE_PARAMETERS_END();
    binary_reader *r = reader_instance(Z_OBJ_P(ZEND_THIS));
    size_t used;
    record_status status = r->buffer ? read_plan(instance(format)->plan,
        (const unsigned char *)ZSTR_VAL(r->buffer) + r->position,
        ZSTR_LEN(r->buffer) - r->position, false, &used, return_value) : INVALID;
    if (status != COMPLETE) {
        decode_error(status, r->position, -1);
        RETURN_THROWS();
    }
    r->position += used;
}

static const zend_function_entry reader_methods[] = {
    PHP_ME(Reader, __construct, reader_ctor, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, remaining, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readUInt8, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readInt8, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readUInt16BE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readUInt32BE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readUInt64BE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readInt16BE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readInt32BE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readInt64BE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readUInt16LE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readUInt32LE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readUInt64LE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readInt16LE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readInt32LE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readInt64LE, reader_integer, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readFloat32BE, reader_float, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readFloat64BE, reader_float, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readFloat32LE, reader_float, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readFloat64LE, reader_float, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, readBytes, reader_bytes, ZEND_ACC_PUBLIC)
    PHP_ME(Reader, read, reader_format, ZEND_ACC_PUBLIC)
    PHP_FE_END
};

static void register_reader(void)
{
    zend_class_entry ce;
    INIT_NS_CLASS_ENTRY(ce, "Binary", "Reader", reader_methods);
    zend_class_entry *cls = zend_register_internal_class(&ce);
    cls->ce_flags |= ZEND_ACC_FINAL | ZEND_ACC_NOT_SERIALIZABLE | ZEND_ACC_NO_DYNAMIC_PROPERTIES;
    cls->create_object = create_reader;
    memcpy(&reader_handlers, zend_get_std_object_handlers(), sizeof(reader_handlers));
    reader_handlers.offset = offsetof(binary_reader, std);
    reader_handlers.free_obj = free_reader;
    reader_handlers.clone_obj = NULL;
    cls->default_object_handlers = &reader_handlers;
}
