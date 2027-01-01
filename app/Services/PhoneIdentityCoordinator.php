<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One connection-bound serialization boundary for supported person identity writers. */
final class PhoneIdentityCoordinator
{
    private const LOCK = 'asmcrm:phone-identity:v1';
    private static ?\PDO $heldPdo = null;

    public static function run(callable $operation, int $attempts = 1): mixed
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            throw new \RuntimeException('phone_identity_requires_mysql');
        }
        $pdo = $connection->getPdo();
        if (self::$heldPdo !== null) {
            if (self::$heldPdo !== $pdo || $connection->transactionLevel() < 1) {
                throw new \RuntimeException('phone_identity_connection_or_transaction_changed');
            }
            return $operation();
        }
        if ($connection->transactionLevel() !== 0) {
            throw new \RuntimeException('phone_identity_outer_transaction_not_coordinated');
        }
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $statement->execute([self::LOCK]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new \RuntimeException('phone_identity_lock_unavailable');
        }
        self::$heldPdo = $pdo;
        try {
            return $connection->transaction(function () use ($operation, $connection, $pdo) {
                if ($connection->getPdo() !== $pdo) throw new \RuntimeException('phone_identity_connection_changed');
                $result=$operation();
                if ($connection->getPdo() !== $pdo) throw new \RuntimeException('phone_identity_connection_changed');
                $check=$pdo->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
                $check->execute([self::LOCK]);
                if ((int)$check->fetchColumn() !== 1) throw new \RuntimeException('phone_identity_lock_lost');
                return $result;
            }, $attempts);
        } finally {
            self::$heldPdo = null;
            // Release the exact PDO used for GET_LOCK; never reconnect to release.
            $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $statement->execute([self::LOCK]);
            if ((int) $statement->fetchColumn() !== 1) throw new \RuntimeException('phone_identity_lock_lost');
        }
    }

    public static function canonical(?string $value): ?string
    {
        $raw=trim((string) $value);
        if (! preg_match('/\A\+?[0-9 ().-]+\z/', $raw)) return null;
        $digits=preg_replace('/\D+/', '', $raw);
        $international=str_starts_with($raw, '+') || str_starts_with($digits, '00');
        if (str_starts_with($digits, '00')) $digits=substr($digits, 2);
        if (! $international && strlen($digits)===11 && $digits[0]==='8') $digits='7'.substr($digits, 1);
        return preg_match('/\A[0-9]{8,15}\z/', $digits) ? $digits : null;
    }

    private static function counts(mixed $numbers): array
    {
        if (is_string($numbers)) $numbers=json_decode($numbers,true);
        $counts=[];
        foreach (is_array($numbers) ? $numbers : [] as $entry) {
            $phone=is_array($entry) && is_string($entry['value'] ?? null) ? self::canonical($entry['value']) : null;
            if ($phone !== null) $counts[$phone]=($counts[$phone] ?? 0)+1;
        }
        return $counts;
    }

    /** Current, locking scan; caller must already own the identity boundary. */
    public static function matchingPersonIds(string $value): array
    {
        if (self::$heldPdo === null || DB::connection()->getPdo() !== self::$heldPdo || DB::transactionLevel() < 1) {
            throw new \RuntimeException('phone_identity_not_coordinated');
        }
        $phone=self::canonical($value);
        if ($phone === null) return [];
        $matches=[];
        foreach (DB::table('persons')->whereNotNull('contact_numbers')->orderBy('id')->lockForUpdate()->cursor() as $person) {
            if (isset(self::counts($person->contact_numbers)[$phone])) $matches[]=(int)$person->id;
        }
        return $matches;
    }

    /** Presentation/prevalidation exemption only; the locked write still rechecks current state. */
    public static function isExistingPersonPhone(mixed $personId, mixed $value): bool
    {
        if (! is_numeric($personId) || ! is_string($value)) return false;
        $phone=self::canonical($value);
        if ($phone === null) return false;
        $person=DB::table('persons')->where('id',(int)$personId)->first(['contact_numbers']);
        return $person && isset(self::counts($person->contact_numbers)[$phone]);
    }

    /** Must be called after run() and before each actual person write. */
    public static function assertSafeChange(mixed $incoming, ?int $personId = null): void
    {
        if (self::$heldPdo === null || DB::connection()->getPdo() !== self::$heldPdo || DB::transactionLevel() < 1) {
            throw new \RuntimeException('phone_identity_not_coordinated');
        }
        $old=$personId ? DB::table('persons')->where('id',$personId)->lockForUpdate()->first(['contact_numbers']) : null;
        if ($personId && ! $old) throw new \RuntimeException('phone_identity_person_missing');
        $prior=self::counts($old?->contact_numbers);$next=self::counts($incoming);
        $new=[];
        foreach ($next as $phone=>$count) {
            if ($count > 1 && $count > ($prior[$phone] ?? 0)) self::collision();
            if (! isset($prior[$phone])) $new[$phone]=true;
        }
        if (! $new) return;
        $links=DB::table('aidos_sender_links')->whereIn('canonical_phone',array_keys($new))->whereNotNull('person_id');
        if ($personId) $links->where('person_id','<>',$personId);
        if ($links->lockForUpdate()->exists()) self::collision();
        $attribute=DB::table('attributes')->where('entity_type','persons')->where('code','contact_numbers')->lockForUpdate()->first(['is_unique']);
        $unique=(bool) ($attribute?->is_unique ?? false);
        // Locking reads are current reads even under MySQL repeatable-read.
        foreach (DB::table('persons')->whereNotNull('contact_numbers')->orderBy('id')->lockForUpdate()->cursor() as $candidate) {
            if ($personId && (int)$candidate->id===$personId) continue;
            foreach (self::counts($candidate->contact_numbers) as $phone=>$unused) {
                if (! isset($new[$phone])) continue;
                $linked=DB::table('aidos_sender_links')->where('person_id',$candidate->id)
                    ->where(function ($q) use ($phone) {$q->where('canonical_phone',$phone)->orWhereNull('canonical_phone');})
                    ->lockForUpdate()->exists();
                if ($unique || $linked) self::collision();
            }
        }
    }

    private static function collision(): never
    {
        throw \App\Exceptions\PhoneIdentityConflict::withMessages(['contact_numbers' => __('validation.unique_value')]);
    }
}
