<?php
namespace App\Exceptions;

/** A legacy batch has a conflicted row whose original source position is unknown. */
final class LegacyImportRowIdentityMissing extends \RuntimeException
{
    public function __construct() { parent::__construct('legacy_import_row_identity_missing'); }
}
