<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__
    . '/OfficeCl204KozijnSignature.php';

final class OfficeCl204KozijnSignatureRevision
{
    private static function fingerprint(
        array $proof
    ): string {
        $payload = [
            'schema'=>'brebo-kozijn-revision-v1',
            'building_id'=>$proof['building_id'],
            'opname_id'=>$proof['opname_id'],
            'signed_revision'=>$proof['signed_revision'],
            'actor_operator_id'=>$proof['actor_operator_id'],
            'registered_at_utc'=>$proof['registered_at_utc'],
            'content_sha256'=>$proof['content_sha256'],
            'signature_sha256'=>$proof['signature_sha256']
        ];

        return hash(
            'sha256',
            json_encode(
                $payload,
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
            )
        );
    }

    public static function bind(
        array $data,
        int $buildingId,
        int $opnameId,
        int $revision,
        string $actor
    ): array {
        if ($buildingId<1
            || $opnameId<1
            || $revision<1
            || trim($actor)==='') {
            throw new \InvalidArgumentException(
                'Invalid signature revision context'
            );
        }

        if (!OfficeCl204KozijnSignature::verify(
            $data
        )) {
            unset($data['kozijn_ondertekenbewijs']);

            return $data;
        }

        $proof = $data['kozijn_ondertekenbewijs'];

        if (isset($proof['revision_sha256'])) {
            if (!self::verify(
                $data,
                $buildingId,
                $opnameId,
                $revision
            )) {
                throw new \DomainException(
                    'Existing signature revision mismatch'
                );
            }

            return $data;
        }

        $proof['building_id']=$buildingId;
        $proof['opname_id']=$opnameId;
        $proof['signed_revision']=$revision;
        $proof['actor_operator_id']=$actor;
        $proof['registered_at_utc']=gmdate('c');

        $proof['revision_sha256'] =
            self::fingerprint($proof);

        $data['kozijn_ondertekenbewijs']=$proof;

        return $data;
    }

    public static function verify(
        array $data,
        int $buildingId,
        int $opnameId,
        int $currentRevision
    ): bool {
        if (!OfficeCl204KozijnSignature::verify(
            $data
        )) {
            return false;
        }

        $proof = $data['kozijn_ondertekenbewijs'];

        if (($proof['building_id'] ?? null)
                !==$buildingId
            || ($proof['opname_id'] ?? null)
                !==$opnameId
            || !is_int(
                $proof['signed_revision'] ?? null
            )
            || $proof['signed_revision']<1
            || $proof['signed_revision']
                >$currentRevision
            || !is_string(
                $proof['actor_operator_id'] ?? null
            )
            || trim($proof['actor_operator_id'])===''
            || !is_string(
                $proof['registered_at_utc'] ?? null
            )
            || !is_string(
                $proof['revision_sha256'] ?? null
            )) {
            return false;
        }

        return hash_equals(
            $proof['revision_sha256'],
            self::fingerprint($proof)
        );
    }
}
