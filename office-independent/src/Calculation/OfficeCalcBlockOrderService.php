<?php
declare(strict_types=1);
namespace Brebo\Office\Calculation;

use DomainException;
use PDO;

require_once __DIR__.'/OfficeCalcCrmDraftAccess.php';
require_once __DIR__.'/OfficeCalcDraftCollaboration.php';
require_once __DIR__.'/OfficeCalcHeadingRepository.php';
require_once __DIR__.'/OfficeCalcLineRules.php';

/**
 * Native adapter for CalculationBlockOrderManager's existing block semantics:
 * every row/recipe exactly once, whole recipes move to a leaf, one transaction.
 * Uses native public identities and canonical sort_order/heading links only.
 * No recipe snapshot, quantity, price, version total or financial rule is written.
 */
final class OfficeCalcBlockOrderService
{
    public function __construct(private readonly PDO $db) {}

    public static function available(): bool
    {
        foreach (['OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED', 'OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED',
            'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED', 'OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag) !== 'enabled') return false;
        return true;
    }

    public function blocks(int $draft, int $actor, callable $rights): array
    {
        return $this->locked($draft, $actor, $rights, function() use ($draft): array {
            return $this->model((new OfficeCalcDraftCollaboration($this->db))->state($draft));
        });
    }

    /** Null before appends in the target leaf; a null heading explicitly unassigns. */
    public function move(int $draft, int $actor, string $blockKey, ?string $beforeBlockKey,
        ?int $headingId, callable $rights, string $expectedRevision): array
    {
        if ($headingId !== null && $headingId < 1) throw new DomainException('Kies een geldige eindparagraaf.');
        return $this->locked($draft, $actor, $rights, function() use ($draft, $actor, $blockKey, $beforeBlockKey, $headingId, $expectedRevision): array {
            $audit = new OfficeCalcDraftCollaboration($this->db);
            $before = $audit->state($draft);
            $audit->expect($expectedRevision, $before);
            $model = $this->model($before);
            if (!$model['can_move']) throw new DomainException('Alleen een onvergrendeld calculatieconcept kan worden ingedeeld.');
            $version = $model['version_id'];
            $byKey = array_column($model['blocks'], null, 'key');
            if (!isset($byKey[$blockKey])) throw new DomainException('Dit blok hoort niet bij deze calculatieversie.');
            $moving = $byKey[$blockKey];
            if ($headingId !== null && !isset(array_column($model['headings'], null, 'id')[$headingId]))
                throw new DomainException('Kies een eindparagraaf van deze calculatieversie.');
            if ($beforeBlockKey !== null && ($beforeBlockKey === $blockKey || !isset($byKey[$beforeBlockKey])
                || $byKey[$beforeBlockKey]['heading_conflict'] || $byKey[$beforeBlockKey]['heading_id'] !== $headingId))
                throw new DomainException('Het vóórblok moet een ander blok in de gekozen eindparagraaf zijn.');

            $ordered = array_values(array_filter($model['blocks'], static fn(array $block): bool => $block['key'] !== $blockKey));
            $position = count($ordered);
            if ($beforeBlockKey !== null) {
                foreach ($ordered as $index => $block) if ($block['key'] === $beforeBlockKey) { $position = $index; break; }
            } else {
                foreach ($ordered as $index => $block)
                    if (!$block['heading_conflict'] && $block['heading_id'] === $headingId) $position = $index + 1;
            }
            array_splice($ordered, $position, 0, [$moving]);
            $headingChanged = $moving['heading_conflict'] || $moving['heading_id'] !== $headingId;

            // The complete block list is server-resolved. A caller cannot omit,
            // duplicate or independently move a generated recipe subrow.
            $rowIds = [];
            foreach ($ordered as $block) foreach ($block['row_ids'] as $id) $rowIds[] = $id;
            $expectedIds = array_map(static fn(array $row): int => (int)$row['id'], $before['lines']);
            // A historical recipe may be interleaved with loose rows. Its
            // unchanged first position is not a no-op until all subrows form
            // one contiguous block in the canonical order as well.
            if (!$headingChanged && $rowIds === $expectedIds) return $model;
            $actualIds = $rowIds;
            sort($expectedIds); sort($actualIds);
            if ($actualIds !== $expectedIds || count(array_unique($actualIds)) !== count($actualIds))
                throw new DomainException('De blokvolgorde moet elke bestaande calculatieregel precies eenmaal bevatten.');
            $update = $this->db->prepare('UPDATE calculation_lines SET sort_order=? WHERE id=? AND version_id=?');
            $currentRows = array_column($before['lines'], null, 'id');
            foreach ($rowIds as $index => $id) {
                $sort = ($index + 1) * 10;
                if ((int)$currentRows[$id]['sort_order'] === $sort) continue;
                $update->execute([$sort, $id, $version]);
                if ($update->rowCount() !== 1) throw new DomainException('Een calculatieregel is intussen gewijzigd.');
            }
            if ($headingChanged) {
                $headings = new OfficeCalcHeadingRepository($this->db);
                $remove = $this->db->prepare('DELETE FROM office_calc_heading_line_links WHERE calculation_line_id=?');
                foreach ($moving['row_ids'] as $id) {
                    if ($headingId === null) $remove->execute([$id]);
                    else $headings->assign($version, $headingId, $id);
                }
            }
            $after = $audit->state($draft);
            // Reclassification must retain valid target weights for an existing
            // distribution. This validates its existing rule; it writes no money.
            OfficeCalcLineRules::allocations($after['lines'], (new OfficeCalcHeadingRepository($this->db))->list($version), $after['heading_links'] ?? []);
            $target = $headingId === null ? 'nog niet ingedeeld' : 'eindparagraaf #'.$headingId;
            $reason = ($moving['type'] === 'recipe' ? 'Volledig receptblok ' : 'Calculatieregel ').$moving['label'].' verplaatst naar '.$target
                .($beforeBlockKey === null ? ', achteraan' : ', vóór '.$byKey[$beforeBlockKey]['label']);
            $audit->record($draft, $actor, 'line_saved', mb_substr($reason, 0, 1000), $before, $after);
            return $this->model($audit->state($draft));
        });
    }

    private function locked(int $draft, int $actor, callable $rights, callable $operation): array
    {
        if (!self::available() || min($draft, $actor) < 1 || $this->db->inTransaction())
            throw new DomainException('Blokvolgorde is niet beschikbaar.');
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT id FROM office_calc_crm_drafts WHERE id=?'.($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
            $q->execute([$draft]);
            if ($q->fetchColumn() === false) throw new DomainException('Calculatie ontbreekt.');
            (new OfficeCalcCrmDraftAccess($this->db))->assertCanManage($actor, $draft, $rights);
            if (!(new OfficeCalcDraftCollaboration($this->db))->canEdit($actor, $draft))
                throw new DomainException('Geen bewerkrecht voor deze calculatie.');
            $result = $operation();
            $this->db->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function model(array $state): array
    {
        $version = $state['version'] === null ? null : (int)$state['version']['id'];
        $headings = $version === null ? [] : (new OfficeCalcHeadingRepository($this->db))->list($version);
        $headingIds = array_column($headings, null, 'id');
        $links = [];
        foreach ($state['heading_links'] ?? [] as $link) {
            $lineId = (int)$link['calculation_line_id'];
            if (isset($links[$lineId]) || !isset($headingIds[(int)$link['heading_id']]))
                throw new DomainException('Een paragraafkoppeling hoort niet bij deze calculatieversie.');
            $links[$lineId] = (int)$link['heading_id'];
        }
        $blocks = [];
        $publicIds = [];
        foreach ($state['lines'] as $row) {
            $code = (string)($row['code'] ?? '');
            if (($row['line_type'] ?? '') !== 'item' || !preg_match('/^[LMESO]:([A-Za-z0-9_-]{1,60})$/D', $code, $matches))
                throw new DomainException('Deze versie bevat regels die niet via de native blokvolgorde kunnen worden verplaatst.');
            $publicId = $matches[1];
            if (isset($publicIds[$publicId])) throw new DomainException('Calculatieregelidentiteit is niet uniek.');
            $publicIds[$publicId] = true;
            $details = json_decode((string)($row['source_details'] ?? ''), true);
            $metadata = is_array($details) ? ($details['_office_recipe_v1'] ?? null) : null;
            $isRecipe = $metadata !== null || str_starts_with($publicId, 'rcp-') || ($row['price_source_type'] ?? '') === 'recipe';
            $key = 'line:'.$publicId;
            $label = (string)$row['description'];
            if ($isRecipe) {
                if (!is_array($metadata) || !is_string($metadata['instance_id'] ?? null)
                    || !preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $metadata['instance_id'])
                    || !is_array($metadata['source'] ?? null) || !is_array($metadata['input'] ?? null)
                    || !preg_match('/^rcp-'.preg_quote($metadata['instance_id'], '/').'-[A-Za-z0-9_-]{1,24}$/D', $publicId))
                    throw new DomainException('Receptbron is onvolledig; afzonderlijke subregels kunnen niet worden verplaatst.');
                $key = 'recipe:'.$metadata['instance_id'];
                $label = trim((string)($metadata['name'] ?? $metadata['input']['recipe_name'] ?? '')) ?: $label;
            }
            $heading = $links[(int)$row['id']] ?? null;
            if (!isset($blocks[$key])) $blocks[$key] = [
                'key' => $key, 'type' => $isRecipe ? 'recipe' : 'line', 'label' => $label,
                'heading_id' => $heading, 'heading_ids' => [], 'heading_conflict' => false,
                'line_ids' => [], 'row_ids' => [], 'row_count' => 0, 'sort_order' => (int)$row['sort_order'],
            ];
            $blocks[$key]['line_ids'][] = $publicId;
            $blocks[$key]['row_ids'][] = (int)$row['id'];
            $blocks[$key]['row_count']++;
            if (!in_array($heading, $blocks[$key]['heading_ids'], true)) $blocks[$key]['heading_ids'][] = $heading;
            if (count($blocks[$key]['heading_ids']) > 1) {
                $blocks[$key]['heading_conflict'] = true;
                $blocks[$key]['heading_id'] = null;
            }
        }
        return [
            'blocks' => array_values($blocks),
            'headings' => array_values(array_filter($headings, static fn(array $heading): bool => ($heading['depth'] ?? 0) > 0 && ($heading['is_leaf'] ?? false))),
            'token' => (new OfficeCalcDraftCollaboration($this->db))->token($state), 'version_id' => $version,
            'can_move' => $blocks !== [] && ($state['calculation']['status'] ?? '') === 'draft'
                && ($state['version']['status'] ?? '') === 'draft' && empty($state['version']['locked_at']),
        ];
    }
}
