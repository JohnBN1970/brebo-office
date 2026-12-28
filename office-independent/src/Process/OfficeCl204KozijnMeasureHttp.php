<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__
    . '/OfficeCl204KozijnMeasureContract.php';

final class OfficeCl204KozijnMeasureHttp
{
    public const MAX_BODY_BYTES = 262144;

    public static function decode(
        string $contentType,
        string $body
    ): array {
        $mime=strtolower(trim(
            explode(';',$contentType,2)[0]
        ));

        if ($mime!=='application/json') {
            throw new \InvalidArgumentException(
                'JSON content-type verplicht'
            );
        }

        if ($body===''
            || strlen($body)>self::MAX_BODY_BYTES) {
            throw new \InvalidArgumentException(
                'Ongeldige aanvraaggrootte'
            );
        }

        try {
            $payload=json_decode(
                $body,true,32,JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(
                'Ongeldige JSON',0,$e
            );
        }

        if (!is_array($payload)
            || array_is_list($payload)) {
            throw new \InvalidArgumentException(
                'JSON-object verplicht'
            );
        }

        OfficeCl204KozijnMeasureContract::validate(
            $payload
        );

        return $payload;
    }

    public static function response(
        int $status,
        array $data
    ): array {
        return [
            'status'=>$status,
            'headers'=>[
                'Content-Type'=>
                    'application/json; charset=utf-8',
                'Cache-Control'=>
                    'private, no-store',
                'X-Content-Type-Options'=>
                    'nosniff'
            ],
            'body'=>json_encode(
                $data,
                JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_UNICODE
            )
        ];
    }

    public static function error(
        int $status,
        string $code
    ): array {
        return self::response(
            $status,
            [
                'ok'=>false,
                'error'=>$code
            ]
        );
    }

    public static function dispatch(
        string $method,
        int $operatorId,
        int $buildingId,
        int $opnameId,
        bool $requestAuthorized,
        string $contentType,
        string $body,
        callable $load,
        callable $save
    ): array {
        // Authentication and request authorization
        // must be performed by the existing host.

        if (!$requestAuthorized || $operatorId<1) {
            return self::error(
                403,'ACCESS_DENIED'
            );
        }

        if ($buildingId<1 || $opnameId<1) {
            return self::error(
                400,'INVALID_CONTEXT'
            );
        }

        if (!in_array(
            $method,['GET','PUT'],true
        )) {
            $response=self::error(
                405,'METHOD_NOT_ALLOWED'
            );

            $response['headers']['Allow']='GET, PUT';

            return $response;
        }

        if ($method==='PUT') {
            try {
                $payload=self::decode(
                    $contentType,$body
                );
            } catch (\InvalidArgumentException $e) {
                return self::error(
                    422,'INVALID_SUBMISSION'
                );
            }
        }

        try {
            if ($method==='GET') {
                return self::response(
                    200,
                    $load(
                        $operatorId,
                        $buildingId,
                        $opnameId
                    )
                );
            }

            return self::response(
                200,
                $save(
                    $operatorId,
                    $buildingId,
                    $opnameId,
                    $payload
                )
            );

        } catch (\InvalidArgumentException $e) {
            return self::error(
                422,'INVALID_SUBMISSION'
            );

        } catch (\PDOException $e) {
            return self::error(
                500,'STORAGE_ERROR'
            );

        } catch (\RuntimeException $e) {
            $message=$e->getMessage();

            if (
                str_starts_with(
                    $message,'Revisieconflict:'
                )
                || $message==='Opname is inmiddels gewijzigd'
                || str_starts_with(
                    $message,'Opname gewijzigd'
                )
            ) {
                return self::error(
                    409,'REVISION_CONFLICT'
                );
            }

            if (
                str_starts_with(
                    $message,'Geen toegang'
                )
                || str_starts_with(
                    $message,'Geen schrijfrechten'
                )
            ) {
                return self::error(
                    403,'ACCESS_DENIED'
                );
            }

            if (
                $message==='Opname niet gevonden'
                || $message==='Conceptopname niet beschikbaar'
                || $message==='Conceptopname niet gevonden'
            ) {
                return self::error(
                    404,'OPNAME_UNAVAILABLE'
                );
            }

            return self::error(
                500,'INTERNAL_ERROR'
            );

        } catch (\Throwable $e) {
            return self::error(
                500,'INTERNAL_ERROR'
            );
        }
    }
}
