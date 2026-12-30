<?php

declare(strict_types=1);

namespace App\Storage;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;
use Trademinator\TelegramProtocol\ControlFailure;
use Trademinator\TelegramProtocol\ControlMessage;
use Trademinator\TelegramProtocol\ControlOperation;

final class InstanceCredentials
{
    public function __construct(private MetadataEvents $events) {}

    public function authenticate(string $id, #[\SensitiveParameter] string $secret): ?int
    {
        try {
            $row = DB::table('proxy_instances')->where('id', $id)->first();
            // Spend one hash operation even for an unknown registration.
            if (! $row) {
                Hash::make($secret);
            } elseif (Hash::check($secret, $row->credential_hash) && $row->revoked_at === null
                && $this->current($id, (int) $row->credential_version)) {
                return (int) $row->credential_version;
            }
            $this->events->security('authentication_failed');

            return null;
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
    }

    public function current(string $id, int $version): bool
    {
        try {
            return DB::table('proxy_instances')->where('id', $id)
                ->where('credential_version', $version)->whereNull('revoked_at')->exists();
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
    }

    public function handle(#[\SensitiveParameter] ControlMessage $message, #[\SensitiveParameter] string $authorization): ?ControlFailure
    {
        $id = $message->instanceId;
        $fields = $message->jsonSerialize();
        $operation = $message->operation;
        try {
            if ($operation === ControlOperation::Register) {
                $hash = Hash::make($fields['secret']);

                return DB::transaction(function () use ($id, $hash) {
                    try {
                        DB::table('proxy_instances')->insert(['id' => $id, 'credential_hash' => $hash,
                            'created_at' => now(), 'updated_at' => now()]);
                    } catch (UniqueConstraintViolationException) {
                        return ControlFailure::RegistrationConflict;
                    }
                    $this->events->security('registration_created');

                    return null;
                });
            }
            if ($operation === ControlOperation::Authenticate) {
                return $this->authenticate($id, $fields['secret']) === null ? ControlFailure::Unauthenticated : null;
            }
            if (! in_array($operation, [ControlOperation::RotateCredentials, ControlOperation::RevokeInstance], true)
                || ! preg_match('/\ABearer ([0-9a-f]{64})\z/', $authorization, $matches)
                || ($version = $this->authenticate($id, $matches[1])) === null) {
                return ControlFailure::Unauthenticated;
            }
            $changes = ['credential_version' => $version + 1, 'updated_at' => now()];
            $revoke = $operation === ControlOperation::RevokeInstance;
            if ($revoke) {
                $changes['revoked_at'] = now();
            } else {
                if (hash_equals($matches[1], $fields['new_secret'])) {
                    return ControlFailure::OperationFailed;
                }
                $changes['credential_hash'] = Hash::make($fields['new_secret']);
            }

            return DB::transaction(function () use ($id, $version, $changes, $revoke) {
                // Compare at write time so competing changes cannot reuse stale authority.
                if (DB::table('proxy_instances')->where('id', $id)->whereNull('revoked_at')
                    ->where('credential_version', $version)->update($changes) !== 1) {
                    return ControlFailure::Unauthenticated;
                }
                if ($revoke) {
                    DB::table('proxy_pairings')->where('instance_id', $id)->whereNull('revoked_at')
                        ->update(['revoked_at' => now(), 'updated_at' => now()]);
                }
                $this->events->security($revoke ? 'instance_revoked' : 'credentials_rotated');

                return null;
            });
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
    }
}
