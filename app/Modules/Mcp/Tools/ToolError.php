<?php

namespace App\Modules\Mcp\Tools;

use RuntimeException;

/** A problem the caller can fix (bad input, unknown project). Returned to the model as a tool error. */
class ToolError extends RuntimeException {}
