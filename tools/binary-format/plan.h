/* Each immutable node owns references to its children. Factories only link
 * existing nodes, so the graph is acyclic even for recursive formats. */
typedef enum {
    NUMBER, FLOAT_VALUE, RAW_BYTES, TEXT_INT, TEXT_FLOAT, LITERAL, PREFIXED,
    LIST_ITEMS, MAP_ITEMS, RECORD, VARIANT, RECURSIVE, SELF_REF
} plan_kind;

#define MAX_FORMAT_DEPTH 64

typedef struct {
    zend_string *key;
    zend_ulong index;
    binary_format *value;
    struct format_plan *scalar; /* Borrowed from value for flat records. */
} member;

typedef struct format_plan {
    plan_kind kind;
    unsigned depth;
    bool needs_end;
    /* Borrowed from a descendant. Only a recursive wrapper binds this token. */
    struct format_plan *unbound;
    char prefix;
    union {
        zend_array *cases;
        binary_format *body;
        zend_string *text;
        zend_long size;
        char float_code;
        struct {
            binary_format *key, *value;
            zend_long count;
        } items;
        struct {
            binary_format *value;
            zend_long sentinel;
            bool nullable;
            bool includes_prefix;
        } sized;
        struct {
            member *fields;
            bool flat, packed;
            uint32_t count;
        } record;
    };
} format_plan;

/* Invocation-local binding shared by both directions. Descending into a
 * child copies the scope so the next sibling sees its parent's binding. */
typedef struct {
    format_plan *root;
    unsigned depth;
} format_scope;

static inline format_plan *enter_plan(format_plan *plan, format_scope *scope)
{
    if (++scope->depth > MAX_FORMAT_DEPTH) {
        return NULL;
    }
    if (plan->kind == RECURSIVE) {
        scope->root = plan->body->plan;
        return scope->root;
    }
    if (plan->kind == SELF_REF) {
        return scope->root && scope->root->unbound == plan ? scope->root : NULL;
    }
    return plan;
}

static void free_plan(format_plan *plan)
{
    switch (plan->kind) {
        case VARIANT:
            zend_array_release(plan->cases);
            break;
        case LITERAL:
            zend_string_release(plan->text);
            break;
        case PREFIXED:
            OBJ_RELEASE(&plan->sized.value->std);
            break;
        case RECURSIVE:
            OBJ_RELEASE(&plan->body->std);
            break;
        case MAP_ITEMS:
        case LIST_ITEMS:
            if (plan->items.key) {
                OBJ_RELEASE(&plan->items.key->std);
            }
            OBJ_RELEASE(&plan->items.value->std);
            break;
        case RECORD:
            for (uint32_t i = 0; i < plan->record.count; ++i) {
                member *m = &plan->record.fields[i];
                if (m->key) {
                    zend_string_release(m->key);
                }
                OBJ_RELEASE(&m->value->std);
            }
            efree(plan->record.fields);
            break;
        default:
            break;
    }
    efree(plan);
}
