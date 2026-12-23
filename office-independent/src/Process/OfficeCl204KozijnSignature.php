<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

final class OfficeCl204KozijnSignature
{
    private static function canonical(
        mixed $value
    ): mixed {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value,SORT_STRING);
        }

        foreach ($value as $key=>$item) {
            $value[$key] = self::canonical($item);
        }

        return $value;
    }

    public static function contentHash(
        array $data
    ): string {
        $form = $data['kozijnopname'] ?? [];

        unset($form['ondertekening']);

        $payload = [
            'schema'=>'brebo-kozijnopname-v1',
            'kozijnopname'=>$form,
            'kozijn_fotobewijs'=>
                $data['kozijn_fotobewijs'] ?? []
        ];

        return hash(
            'sha256',
            json_encode(
                self::canonical($payload),
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
            )
        );
    }

    private static function signatureHash(
        array $signature
    ): string {
        return hash(
            'sha256',
            json_encode(
                self::canonical($signature),
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
            )
        );
    }

    public static function protect(
        array $previous,
        array $next
    ): array {
        // Never trust client-provided integrity metadata.
        unset($next['kozijn_ondertekenbewijs']);

        if (!isset($next['kozijnopname'])) {
            return $next;
        }

        $signature =
            $next['kozijnopname']['ondertekening']
            ?? [];

        if (($signature['akkoord_opname'] ?? '')
            !=='Ja') {
            return $next;
        }

        $hash = self::contentHash($next);

        $signatureHash = self::signatureHash(
            $signature
        );

        $oldProof =
            $previous['kozijn_ondertekenbewijs']
            ?? null;

        $oldSignature =
            $previous['kozijnopname']['ondertekening']
            ?? [];

        if (($oldSignature['akkoord_opname'] ?? '')
            ==='Ja') {

            if (self::contentHash($previous)!==$hash) {
                $next['kozijnopname']['ondertekening'] = [
                    'naam_ondertekenaar'=>'',
                    'datum_ondertekening'=>'',
                    'akkoord_opname'=>'Nee',
                    'handtekening'=>''
                ];

                return $next;
            }

            if (is_array($oldProof)
                && self::verify($previous)
                && ($oldProof['signature_sha256'] ?? '')
                    ===$signatureHash) {
                $next['kozijn_ondertekenbewijs'] =
                    $oldProof;

                return $next;
            }

            // Existing unverified signatures must be
            // confirmed again, not silently certified.
            if (!self::verify($previous)
                && self::signatureHash($oldSignature)
                    ===$signatureHash) {
                $next['kozijnopname']['ondertekening'] = [
                    'naam_ondertekenaar'=>'',
                    'datum_ondertekening'=>'',
                    'akkoord_opname'=>'Nee',
                    'handtekening'=>''
                ];

                return $next;
            }
        }

        $next['kozijn_ondertekenbewijs'] = [
            'schema'=>'brebo-kozijn-signature-v1',
            'content_sha256'=>$hash,
            'signature_sha256'=>$signatureHash,
            'registered_at_utc'=>gmdate('c')
        ];

        return $next;
    }

    public static function verify(array $data): bool
    {
        $proof =
            $data['kozijn_ondertekenbewijs']
            ?? null;

        $signature =
            $data['kozijnopname']['ondertekening']
            ?? [];

        if (!is_array($proof)
            || ($proof['schema'] ?? '')
                !=='brebo-kozijn-signature-v1'
            || ($signature['akkoord_opname'] ?? '')
                !=='Ja'
            || !is_string(
                $proof['content_sha256'] ?? null
            )
            || !is_string(
                $proof['signature_sha256'] ?? null
            )) {
            return false;
        }

        return hash_equals(
            $proof['content_sha256'],
            self::contentHash($data)
        ) && hash_equals(
            $proof['signature_sha256'],
            self::signatureHash($signature)
        );
    }
}
