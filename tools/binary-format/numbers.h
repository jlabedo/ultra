/* Integer codes are private to the engine. A PHP int must represent the value. */
static inline unsigned prefix_width(char code)
{
    switch (code) {
        case 'c': case 'C': return 1;
        case 's': case 'n': case 'h': case 'v': return 2;
        case 'i': case 'N': case 'l': case 'V': return 4;
        case 'q': case 'J': case 'j': case 'P': return 8;
        default: return 0;
    }
}

static inline bool little_endian(char code)
{
    return code == 'v' || code == 'V' || code == 'P' || code == 'h' ||
        code == 'l' || code == 'j' || code == 'g' || code == 'e';
}

static bool fits_prefix(zend_long value, char code)
{
    switch (code) {
        case 'c': return value >= INT8_MIN && value <= INT8_MAX;
        case 's': case 'h': return value >= INT16_MIN && value <= INT16_MAX;
        case 'i': case 'l': return value >= INT32_MIN && value <= INT32_MAX;
        case 'q': case 'j': return true;
        case 'J': case 'P': return value >= 0;
        default: return value >= 0 && value < (INT64_C(1) << (8 * prefix_width(code)));
    }
}

static inline uint32_t read32(const unsigned char *p, bool le)
{
    if (le) {
        return ((uint32_t)p[3] << 24) | (p[2] << 16) | (p[1] << 8) | p[0];
    }
    return ((uint32_t)p[0] << 24) | (p[1] << 16) | (p[2] << 8) | p[3];
}

static inline uint64_t read64(const unsigned char *p, bool le)
{
    return ((uint64_t)read32(p + (le ? 4 : 0), le) << 32) | read32(p + (le ? 0 : 4), le);
}

static zend_always_inline bool read_integer(const unsigned char *p, char code, zend_long *out)
{
    switch (code) {
        case 'c': *out = (int8_t)*p; break;
        case 'C': *out = *p; break;
        case 's': *out = (int16_t)(p[0] * 256 + p[1]); break;
        case 'n': *out = p[0] * 256 + p[1]; break;
        case 'h': *out = (int16_t)(p[1] * 256 + p[0]); break;
        case 'v': *out = p[1] * 256 + p[0]; break;
        case 'i': case 'l': *out = (int32_t)read32(p, code == 'l'); break;
        case 'N': case 'V': *out = read32(p, code == 'V'); break;
        default:
            *out = (int64_t)read64(p, little_endian(code));
            return *out >= 0 || code == 'q' || code == 'j';
    }
    return true;
}

static inline unsigned float_width(char code)
{
    return code == 'G' || code == 'g' ? 4 : 8;
}

static inline double read_float(const unsigned char *p, char code)
{
    if (float_width(code) == 4) {
        uint32_t bits = read32(p, little_endian(code));
        float v;
        memcpy(&v, &bits, sizeof(v));
        return v;
    }
    uint64_t bits = read64(p, little_endian(code));
    double v;
    memcpy(&v, &bits, sizeof(v));
    return v;
}

static bool decode_integer(const char *p, size_t n, zval *out)
{
    bool neg = n && *p == '-';
    if (neg || (n && *p == '+')) {
        ++p;
        --n;
    }
    /* Leading zeros only matter when the input exceeds the digit limit. */
    while (UNEXPECTED(n > 19) && *p == '0') {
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
