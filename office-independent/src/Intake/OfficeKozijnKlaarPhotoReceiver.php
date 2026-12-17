<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

/** Internal test transport. Route must enforce TLS, host, rate and body limits.
 * Separate secret scope prevents a signed intake envelope being used as a photo.
 */
final class OfficeKozijnKlaarPhotoReceiver
{
    public const SOURCE = 'kozijnklaar-photo';
    public const MAX_BYTES = 14000000;

    public function __construct(
        private readonly OfficeIntakeSourceAuthenticator $auth,
        private readonly OfficeIntakeReplayGuard $replays,
        private readonly OfficeKozijnKlaarPhotoRegistry $registry
    ) {}

    /** One image per signed request; retry with a fresh nonce and identical bytes. */
    public function receive(string $raw, string $timestamp, string $signature, string $nonce, int $now): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('photo_payload_size');
        }
        $this->auth->verify(self::SOURCE, $raw, $timestamp, $nonce, $signature, $now);
        try {
            $value = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('invalid_photo_json', 0, $e);
        }
        if (!is_array($value) || count($value) !== 3
            || ($value['version'] ?? null) !== 'kozijnklaar-photo-v1'
            || !is_string($value['request_id'] ?? null)
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/D', $value['request_id'])
            || !is_string($value['image_base64'] ?? null)) {
            throw new \InvalidArgumentException('invalid_photo_envelope');
        }
        $bytes = base64_decode($value['image_base64'], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > 10 * 1024 * 1024
            || base64_encode($bytes) !== $value['image_base64']) {
            throw new \InvalidArgumentException('invalid_photo_encoding');
        }
        $this->replays->reserve(self::SOURCE, $nonce);
        $temp = tmpfile();
        if ($temp === false) {
            throw new \RuntimeException('photo_temp_failed');
        }
        try {
            if (fwrite($temp, $bytes) !== strlen($bytes) || !fflush($temp)) {
                throw new \RuntimeException('photo_temp_write_failed');
            }
            $ids = $this->registry->register($value['request_id'], [stream_get_meta_data($temp)['uri']]);
            return ['request_id' => $value['request_id'], 'document_id' => $ids[0]];
        } finally {
            fclose($temp);
        }
    }
}
