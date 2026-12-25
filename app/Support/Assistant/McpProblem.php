<?php

namespace App\Support\Assistant;

use Exception;

/** Why a message of a program cannot be answered, with the number that the protocol has for it. */
class McpProblem extends Exception
{
    public const PARSE = -32700;

    public const REQUEST = -32600;

    public const METHOD = -32601;

    public const PARAMS = -32602;

    public const INTERNAL = -32603;

    public const HEADER = -32020;

    public const VERSION = -32022;

    public function __construct(public readonly int $kind, string $message, public readonly int $status = 400, public readonly array $more = [])
    {
        parent::__construct($message);
    }
}
