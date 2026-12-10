<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Closure;
use RuntimeException;

final class OfficeReportPhotoManifest
{
    public static function capture(
        array $draft,
        Closure $resolveBytes
    ): array {
        $manifest=[];

        if (!isset($draft['chapters'])
            || !is_array($draft['chapters'])) {
            throw new \RuntimeException(
                'invalid_report_manifest_structure'
            );
        }

        foreach ($draft['chapters'] as $chapter) {
            foreach ($chapter['blocks'] as $block) {
                if (!in_array(
                    $block['type'],
                    ['photo','annotation'],
                    true
                )) {
                    continue;
                }

                $id=(string)($block['data']['document_id']??'');
                $blockId=(string)($block['id']??'');

                if (!preg_match('/^[1-9][0-9]{0,18}$/D',$id)
                    || $blockId===''
                    || isset($manifest[$blockId])) {
                    throw new RuntimeException(
                        'invalid_photo_manifest_entry'
                    );
                }

                $bytes=$resolveBytes($id);

                if (!is_string($bytes)
                    || $bytes===''
                    || strlen($bytes)>16777216) {
                    throw new RuntimeException(
                        'photo_content_unavailable'
                    );
                }

                $manifest[$blockId]=[
                    'document_id'=>$id,
                    'original_sha256'=>hash('sha256',$bytes),
                    'block_sha256'=>hash(
                        'sha256',
                        json_encode(
                            $block,
                            JSON_THROW_ON_ERROR
                            | JSON_UNESCAPED_UNICODE
                            | JSON_UNESCAPED_SLASHES
                        )
                    )
                ];
            }
        }

        ksort($manifest,SORT_STRING);

        return $manifest;
    }

    public static function hash(array $manifest): string
    {
        ksort($manifest,SORT_STRING);

        return hash(
            'sha256',
            json_encode(
                $manifest,
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
            )
        );
    }

    public static function verify(
        array $approvedManifest,
        array $draft,
        Closure $resolveBytes
    ): void {
        $current=self::capture($draft,$resolveBytes);

        if (!hash_equals(
            self::hash($approvedManifest),
            self::hash($current)
        )) {
            throw new RuntimeException(
                'approved_photo_manifest_changed'
            );
        }
    }
}
