<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

final class OfficeCl204KozijnTransport
{
    public static function decode(array $post): array
    {
        if (!array_key_exists(
            'kozijnopname_json',$post
        )) {
            return $post;
        }

        if (array_key_exists('kozijnopname',$post)) {
            throw new \InvalidArgumentException(
                'Dubbele opname-invoer'
            );
        }

        $raw = $post['kozijnopname_json'];

        if (!is_string($raw)
            || $raw===''
            || strlen($raw)>250000) {
            throw new \InvalidArgumentException(
                'Opnamebestand ontbreekt of is te groot'
            );
        }

        try {
            $data = json_decode(
                $raw,true,32,JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(
                'Ongeldige opnamegegevens',
                0,$e
            );
        }

        if (!is_array($data)
            || array_is_list($data)) {
            throw new \InvalidArgumentException(
                'Ongeldige opnamestructuur'
            );
        }

        $post['kozijnopname'] = $data;

        unset($post['kozijnopname_json']);

        return $post;
    }
}
