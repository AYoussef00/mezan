<?php

namespace App\Exceptions\Posting;

/**
 * A line names an account or cost center it may not post to: a main (group)
 * account, a frozen account, a missing required cost center, or a main cost
 * center. Forms surface it against the lines rather than as a page error.
 */
class LineNotPostableException extends PostingValidationException {}
