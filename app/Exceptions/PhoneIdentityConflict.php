<?php
namespace App\Exceptions;

/** Marks the coordinator's own collision without reclassifying unrelated validation. */
final class PhoneIdentityConflict extends \Illuminate\Validation\ValidationException {}
