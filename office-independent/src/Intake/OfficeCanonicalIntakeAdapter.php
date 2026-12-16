<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

/**
 * Maps a trusted upstream intake envelope into the canonical Office contract.
 * Does not authenticate requests, infer buildings or create CRM/project records.
 * A caller must authorize the source and resolve identities before persistence.
 */
final class OfficeCanonicalIntakeAdapter
{
    /**
     * @return array{source:string,request:array,relation_id:?int,marketing_attribution:array}
     */
    public static function map(array $envelope): array
    {
        $source = $envelope['source'] ?? null;
        if (!is_string($source) || !preg_match('/^[a-z][a-z0-9_-]{1,31}$/D', $source)) {
            throw new \InvalidArgumentException('invalid_intake_source');
        }
        $details = null;
        if ($source === 'kozijnklaar') {
            require_once __DIR__ . '/OfficeKozijnKlaarIntakeDetails.php';
            // The first test contract accepts only an unlinked, fictional request.
            $keys = ['source', 'request_id', 'disciplines', 'kozijnklaar_details'];
            if (count($envelope) !== count($keys) || array_diff(array_keys($envelope), $keys) !== []
                || ($envelope['disciplines'] ?? null) !== [OfficeDisciplineCatalog::DELIVERY_INSTALLATION]
                || !is_array($envelope['kozijnklaar_details'] ?? null)) {
                throw new \InvalidArgumentException('kozijnklaar_envelope_invalid');
            }
            $details = OfficeKozijnKlaarIntakeDetails::normalize($envelope['kozijnklaar_details']);
            OfficeKozijnKlaarIntakeDetails::storageJson($details);
        } elseif (array_key_exists('kozijnklaar_details', $envelope)) {
            throw new \InvalidArgumentException('kozijnklaar_source_required');
        }
        $requestId = $envelope['request_id'] ?? null;
        if (!is_string($requestId)) {
            throw new \InvalidArgumentException('invalid_request_id');
        }
        $disciplines = $envelope['disciplines'] ?? null;
        if (!is_array($disciplines)) {
            throw new \InvalidArgumentException('invalid_disciplines');
        }
        $buildingId = $envelope['building_id'] ?? null;
        if ($buildingId !== null && (!is_string($buildingId) || !preg_match('/^[1-9][0-9]{0,18}$/D', $buildingId))) {
            throw new \InvalidArgumentException('invalid_building_id');
        }
        $relationId = $envelope['relation_id'] ?? null;
        if ($relationId !== null && (!is_int($relationId) || $relationId < 1)) {
            throw new \InvalidArgumentException('invalid_relation_id');
        }
        // An unverified address or inferred match is not a verified building id.
        // Identity resolution must be performed by a separate authorized service.
        $plan = OfficeIntakeProcessPlan::prepare([
            'request_id' => $requestId,
            'building_id' => $buildingId,
            'disciplines' => $disciplines,
        ]);
        require_once dirname(__DIR__) . '/Marketing/OfficeCampaignAttribution.php';
        $attribution = \Brebo\Office\Marketing\OfficeCampaignAttribution::fromEnvelope($envelope);
        $mapped = [
            'source' => $source,
            'request' => [
                'request_id' => $plan['request_id'],
                'building_id' => $plan['building_id'],
                'disciplines' => array_map(
                    static fn (array $process): string => $process['discipline'],
                    $plan['processes']
                ),
            ],
            'relation_id' => $relationId,
            'marketing_attribution' => $attribution,
        ];
        if ($details !== null) {
            $mapped['kozijnklaar_details'] = $details;
        }
        return $mapped;
    }

    /**
     * Trusted internal handoff only; caller must enforce source permissions.
     * No direct public API route is registered by this class.
     */
    public static function register(
        OfficeCanonicalIntakeRepository $repository,
        array $envelope
    ): int {
        $mapped = self::map($envelope);
        return $repository->register(
            $mapped['source'],
            $mapped['request'],
            $mapped['relation_id'],
            $mapped['marketing_attribution'],
            $mapped['kozijnklaar_details'] ?? null
        );
    }
}
