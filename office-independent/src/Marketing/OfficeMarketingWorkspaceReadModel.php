<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use PDO;
use PDOException;

/**
 * Read-only received-year CRM cohort. The caller must authorize company CRM
 * reporting before reading this model. Archived/lost leads remain historical
 * outcomes; junk is visible separately and never a conversion denominator.
 *
 * Intake is a separate received-year projection, enabled only by the caller's
 * verified-schema flag. Free-text CRM campaigns never imply intake attribution.
 */
final class OfficeMarketingWorkspaceReadModel
{
    private const GROUP_LIMIT = 200;
    private const OPTION_LIMIT = 500;
    private const RECENT_LIMIT = 20;

    public function __construct(private readonly PDO $db) {}

    public function snapshot(int $year, ?int $sourceId = null, ?string $campaign = null, bool $intakeReady = false): array
    {
        if ($year < 1900 || $year > 9998 || ($sourceId !== null && $sourceId < 1)
            || ($campaign !== null && (mb_strlen($campaign, 'UTF-8') > 255
                || preg_match('/[\x00-\x1f\x7f]/', $campaign)))) {
            throw new \InvalidArgumentException('Invalid marketing cohort filter.');
        }

        $result = [
            'year' => $year,
            'filters' => ['source_id' => $sourceId, 'source_code' => null, 'campaign' => $campaign],
            'available' => false,
            'state' => 'unavailable',
            'summary' => $this->unavailableMetrics(),
            'sources' => [],
            'campaigns' => [],
            'source_options' => [],
            'campaign_options' => [],
            'recent_leads' => [],
            'intake' => $this->unavailableIntake(),
            'limited' => false,
        ];
        $dates = [sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)];
        $cohortWhere = ' WHERE l.received_at >= ? AND l.received_at < ?';
        $cohortParams = $dates;
        if ($sourceId !== null) {
            $cohortWhere .= ' AND l.source_id = ?';
            $cohortParams[] = $sourceId;
        }
        $where = $cohortWhere;
        $params = $cohortParams;
        if ($campaign !== null) {
            // Both MySQL's usual case-insensitive collation and trailing-space
            // comparison would otherwise combine distinct existing CRM text.
            $where .= ' AND '.$this->exactText('l.campaign').' = '.$this->exactText('?');
            $params[] = $campaign;
        }

        try {
            $dealsAvailable = $this->opportunitiesAvailable();
            $from = ' FROM office_crm_leads l LEFT JOIN office_crm_lead_sources s ON s.id = l.source_id';
            if ($dealsAvailable) {
                $from .= ' LEFT JOIN office_crm_opportunities o ON o.id = l.converted_opportunity_id'
                    .' AND l.converted_opportunity_id > 0 AND o.id > 0';
            }
            $metrics = $this->metricSql($dealsAvailable);
            $summary = $this->rows('SELECT '.$metrics.$from.$where, $params)[0];

            $sourceOptions = $this->rows(
                "SELECT id, code, label, active FROM office_crm_lead_sources WHERE id > 0"
                ." AND code IS NOT NULL AND TRIM(code) <> '' ORDER BY label, id LIMIT ".(self::OPTION_LIMIT + 1)
            );
            $limited = count($sourceOptions) > self::OPTION_LIMIT;
            $sourceOptions = array_map(static fn(array $row): array => [
                'id' => (int)$row['id'], 'code' => (string)$row['code'],
                'label' => (string)$row['label'], 'active' => (int)$row['active'] === 1,
            ], array_slice($sourceOptions, 0, self::OPTION_LIMIT));
            if ($sourceId !== null) {
                $selectedSource = $this->rows('SELECT code FROM office_crm_lead_sources WHERE id = ? LIMIT 1', [$sourceId]);
                $result['filters']['source_code'] = $selectedSource === [] ? null : $selectedSource[0]['code'];
            }

            $sources = $this->rows(
                'SELECT l.source_id, s.code AS source_code, s.label AS label, '.$metrics.$from.$where
                .' GROUP BY l.source_id, s.code, s.label ORDER BY leads DESC, s.label, l.source_id LIMIT '.(self::GROUP_LIMIT + 1),
                $params
            );
            $limited = $limited || count($sources) > self::GROUP_LIMIT;
            $sources = array_map(fn(array $row): array => [
                'source_id' => $this->positiveId($row['source_id']),
                'source_code' => $row['source_code'], 'label' => $row['label'],
            ] + $this->metrics($row, $dealsAvailable), array_slice($sources, 0, self::GROUP_LIMIT));

            // Missing/blank text is one attention bucket. Every nonblank value,
            // including "0", retains its exact case and spaces.
            $campaignGroup = "CASE WHEN l.campaign IS NULL OR TRIM(l.campaign) = '' THEN NULL ELSE "
                .$this->exactText('l.campaign').' END';
            $campaigns = $this->rows(
                'SELECT '.$campaignGroup.' AS campaign, '.$metrics.$from.$where
                .' GROUP BY '.$campaignGroup.' ORDER BY leads DESC, campaign LIMIT '.(self::GROUP_LIMIT + 1),
                $params
            );
            $limited = $limited || count($campaigns) > self::GROUP_LIMIT;
            $campaigns = array_map(fn(array $row): array => [
                'campaign' => $row['campaign'],
            ] + $this->metrics($row, $dealsAvailable), array_slice($campaigns, 0, self::GROUP_LIMIT));

            // Ignore the selected campaign so this dropdown never locks itself
            // to one choice; year/source still determine the available cohort.
            $campaignOptions = $this->rows(
                'SELECT DISTINCT '.$this->exactText('l.campaign').' AS campaign FROM office_crm_leads l'
                .$cohortWhere." AND l.campaign IS NOT NULL AND TRIM(l.campaign) <> ''"
                .' ORDER BY campaign LIMIT '.(self::OPTION_LIMIT + 1), $cohortParams
            );
            $limited = $limited || count($campaignOptions) > self::OPTION_LIMIT;
            $campaignOptions = array_column(array_slice($campaignOptions, 0, self::OPTION_LIMIT), 'campaign');

            $recent = $this->rows(
                'SELECT l.id, l.title, l.source_id, s.code AS source_code, s.label AS source_label,'
                .' l.campaign, l.stage, l.status, l.received_at, '
                .($dealsAvailable ? 'o.id' : 'NULL').' AS converted_opportunity_id'.$from.$where
                .' ORDER BY l.received_at DESC, l.id DESC LIMIT '.self::RECENT_LIMIT, $params
            );
            foreach ($recent as &$lead) {
                $lead['id'] = (int)$lead['id'];
                $lead['source_id'] = $this->positiveId($lead['source_id']);
                $lead['converted_opportunity_id'] = $this->positiveId($lead['converted_opportunity_id']);
            }
            unset($lead);

            $result['available'] = true;
            $result['summary'] = $this->metrics($summary, $dealsAvailable);
            $result['state'] = $result['summary']['leads'] === 0 ? 'empty' : 'available';
            $result['sources'] = $sources;
            $result['campaigns'] = $campaigns;
            $result['source_options'] = $sourceOptions;
            $result['campaign_options'] = $campaignOptions;
            $result['recent_leads'] = $recent;
            // All totals above are full SQL aggregates, even when a display
            // list is limited. No partial totals are presented as complete.
            $result['limited'] = $limited;
        } catch (PDOException) {
            return $result;
        }

        if ($intakeReady) {
            $result['intake'] = $this->intake($dates);
        }
        return $result;
    }

    private function metricSql(bool $dealsAvailable): string
    {
        $eligible = "COALESCE(l.stage, '') <> 'junk'";
        $metrics = 'COUNT(*) AS leads,'
            .' COALESCE(SUM(CASE WHEN '.$eligible.' THEN 1 ELSE 0 END), 0) AS eligible_leads,'
            ." COALESCE(SUM(CASE WHEN l.stage = 'junk' THEN 1 ELSE 0 END), 0) AS junk,"
            .' COALESCE(SUM(CASE WHEN '.$eligible." AND (l.campaign IS NULL OR TRIM(l.campaign) = '') THEN 1 ELSE 0 END), 0) AS without_campaign,"
            .' COALESCE(SUM(CASE WHEN '.$eligible." AND (s.id IS NULL OR s.code IS NULL OR TRIM(s.code) = '') THEN 1 ELSE 0 END), 0) AS unknown_source";
        return $metrics.($dealsAvailable
            ? ', COALESCE(SUM(CASE WHEN '.$eligible.' AND o.id IS NOT NULL THEN 1 ELSE 0 END), 0) AS converted_leads,'
                .' COUNT(DISTINCT CASE WHEN '.$eligible.' THEN o.id ELSE NULL END) AS deals'
            : ', NULL AS converted_leads, NULL AS deals');
    }

    private function metrics(array $row, bool $dealsAvailable): array
    {
        $eligible = (int)$row['eligible_leads'];
        $converted = $dealsAvailable ? (int)$row['converted_leads'] : null;
        return [
            'leads' => (int)$row['leads'], 'eligible_leads' => $eligible,
            'converted_leads' => $converted, 'deals' => $dealsAvailable ? (int)$row['deals'] : null,
            'deals_available' => $dealsAvailable,
            'conversion_percent' => $dealsAvailable && $eligible > 0 ? round(100 * $converted / $eligible, 2) : null,
            'junk' => (int)$row['junk'], 'without_campaign' => (int)$row['without_campaign'],
            'unknown_source' => (int)$row['unknown_source'],
        ];
    }

    private function unavailableMetrics(): array
    {
        return [
            'leads' => null, 'eligible_leads' => null, 'converted_leads' => null,
            'deals' => null, 'deals_available' => false, 'conversion_percent' => null,
            'junk' => null, 'without_campaign' => null, 'unknown_source' => null,
        ];
    }

    private function opportunitiesAvailable(): bool
    {
        try {
            $this->rows('SELECT id FROM office_crm_opportunities WHERE 1 = 0');
            return true;
        } catch (PDOException) {
            return false;
        }
    }

    private function intake(array $dates): array
    {
        try {
            $from = ' FROM office_intake_requests r'
                .' LEFT JOIN office_intake_attribution a ON a.request_id = r.id'
                .' LEFT JOIN office_intake_lead_links k ON k.intake_id = r.id AND k.lead_id > 0'
                ." AND TRIM(k.verified_by) <> '' AND k.verified_at IS NOT NULL"
                .' LEFT JOIN office_crm_leads linked ON linked.id = k.lead_id AND linked.id > 0'
                .' WHERE r.received_at >= ? AND r.received_at < ?';
            $counts = $this->rows(
                'SELECT COUNT(DISTINCT r.id) AS requests,'
                .' COUNT(DISTINCT CASE WHEN linked.id IS NOT NULL THEN r.id ELSE NULL END) AS linked_requests,'
                .' COUNT(DISTINCT linked.id) AS linked_leads'.$from, $dates
            )[0];
            $recent = $this->rows(
                'SELECT r.id, r.source, r.source_request_id, r.received_at, a.campaign_id,'
                .' a.campaign_source_code, a.first_touch_channel, linked.id AS lead_id'.$from
                .' ORDER BY r.received_at DESC, r.id DESC LIMIT '.self::RECENT_LIMIT, $dates
            );
            foreach ($recent as &$request) {
                $request['id'] = (int)$request['id'];
                $request['campaign_id'] = $this->positiveId($request['campaign_id']);
                $request['lead_id'] = $this->positiveId($request['lead_id']);
            }
            unset($request);
            $requests = (int)$counts['requests'];
            $linked = (int)$counts['linked_requests'];
            return [
                'available' => true, 'state' => $requests === 0 ? 'empty' : 'available',
                'scope' => 'received_year', 'requests' => $requests,
                'linked_requests' => $linked, 'linked_leads' => (int)$counts['linked_leads'],
                'unlinked_requests' => $requests - $linked, 'recent_requests' => $recent,
            ];
        } catch (PDOException) {
            return $this->unavailableIntake();
        }
    }

    private function unavailableIntake(): array
    {
        return [
            'available' => false, 'state' => 'unavailable', 'scope' => 'received_year',
            'requests' => null, 'linked_requests' => null, 'linked_leads' => null,
            'unlinked_requests' => null, 'recent_requests' => [],
        ];
    }

    private function exactText(string $expression): string
    {
        return 'CAST('.$expression.' AS '.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'BINARY' : 'BLOB').')';
    }

    private function positiveId(mixed $value): ?int
    {
        return $value !== null && (int)$value > 0 ? (int)$value : null;
    }

    private function rows(string $sql, array $params = []): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
