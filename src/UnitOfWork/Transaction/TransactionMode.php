<?php

declare(strict_types=1);

namespace Ultra\Transaction;

enum TransactionMode
{
    /** Start and finalize a transaction. Reject an already active transaction. */
    case Own;

    /** Join an active transaction or own a new one. */
    case JoinOrStart;

    /** Join an active transaction or run the callback without opening one. */
    case JoinIfActive;
}
