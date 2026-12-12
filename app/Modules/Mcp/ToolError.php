<?php

namespace App\Modules\Mcp;

use RuntimeException;

/** A problem with a tool call that the caller can read and correct (returned as isError, not a protocol error). */
class ToolError extends RuntimeException {}
