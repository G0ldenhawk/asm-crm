<?php
namespace App\Exceptions;
/** Only bounded/unknown report state; unrelated errors must propagate. */
final class ImportSummaryUnavailable extends \RuntimeException {}
