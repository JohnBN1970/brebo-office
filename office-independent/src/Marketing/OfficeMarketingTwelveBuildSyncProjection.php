<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use PDO;
use PDOException;

/**
 * Read-only provider staging for the existing Marketing 12Build workspace.
 * No outbound calls, credentials, CRM writes or inferred relation identity.
 */
final class OfficeMarketingTwelveBuildSyncProjection
{
    private const LIMIT = 100;

    public function __construct(private readonly PDO $db) {}

    /** Caller must verify explicit Marketing read access and the schema gate. */
    public function snapshot(bool $ready = false): array
    {
        $unavailable = [
            'state' => 'unavailable', 'last_success_at' => null, 'generation' => null,
            'counts' => null, 'groups' => ['recent' => [], 'archive' => [], 'history' => []],
        ];
        if (!$ready) return $unavailable;

        try {
            $state = $this->state();
            if ($state === null) return $unavailable;
            $generation = (int) $state['generation'];
            if ($generation === 0) {
                if ($state['last_success_at'] !== null || (int)$state['recent_count'] !== 0 || (int)$state['archive_count'] !== 0) return $unavailable;
                return array_replace($unavailable, ['state' => 'not_synced', 'generation' => 0]);
            }
            if ($generation < 0 || !is_string($state['last_success_at'])
                || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $state['last_success_at'])) return $unavailable;

            $statement = $this->db->prepare("SELECT
                COUNT(CASE WHEN seen_generation=? AND collection='recent' THEN 1 END) AS recent,
                COUNT(CASE WHEN seen_generation=? AND collection='archive' THEN 1 END) AS archive,
                COUNT(CASE WHEN seen_generation<? THEN 1 END) AS history,
                COUNT(*) AS stored
                FROM office_twelvebuild_invitations");
            $statement->execute([$generation, $generation, $generation]);
            $counts = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($counts)) return $unavailable;
            $counts = array_map('intval', $counts);
            if ($counts['recent'] !== (int)$state['recent_count']
                || $counts['archive'] !== (int)$state['archive_count']
                || $counts['stored'] !== $counts['recent'] + $counts['archive'] + $counts['history']) return $unavailable;

            $groups = [];
            foreach (['recent', 'archive', 'history'] as $group) {
                $where = $group === 'history' ? 'seen_generation<?' : 'seen_generation=? AND collection=?';
                $params = $group === 'history' ? [$generation] : [$generation, $group];
                $query = $this->db->prepare('SELECT external_id, collection, source_status, source_last_updated,
                    project_name, contractor_name, contractor_coc, first_seen_at, last_seen_at
                    FROM office_twelvebuild_invitations WHERE '.$where
                    .' ORDER BY LENGTH(source_last_updated) DESC, source_last_updated DESC, external_id ASC LIMIT '.self::LIMIT);
                $query->execute($params);
                $groups[$group] = $query->fetchAll(PDO::FETCH_ASSOC);
                if (count($groups[$group]) !== min(self::LIMIT, $counts[$group])) return $unavailable;
            }
            // The writer publishes all rows in a single generation transaction.
            // A concurrent sync must not create mixed-generation screen data.
            if ($this->state() !== $state) return $unavailable;
            return [
                'state' => 'synced', 'last_success_at' => $state['last_success_at'], 'generation' => $generation,
                'counts' => $counts + ['current' => $counts['recent'] + $counts['archive']], 'groups' => $groups,
            ];
        } catch (PDOException) {
            return $unavailable;
        }
    }

    /** Read one persisted invitation regardless of the overview limit; no live API request. */
    public function detail(string $externalId, bool $ready = false): array
    {
        if (!$ready) return ['state'=>'unavailable'];
        if (!preg_match('/^[1-9][0-9]{0,127}$/D', $externalId)) return ['state'=>'not_found'];
        try {
            $query = $this->db->prepare('SELECT i.external_id,i.collection,i.source_status,i.source_last_updated,
                i.project_name,i.contractor_name,i.contractor_coc,i.first_seen_at,i.last_seen_at,i.seen_generation,
                s.generation,s.last_success_at FROM office_twelvebuild_invitations i
                JOIN office_twelvebuild_sync_state s ON s.id=1
                WHERE i.external_id=? AND s.generation>0 AND s.last_success_at IS NOT NULL');
            $query->execute([$externalId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['external_id'] !== $externalId) return ['state'=>'not_found'];
            if ((int)$row['seen_generation'] < 1 || (int)$row['seen_generation'] > (int)$row['generation']
                || !in_array($row['collection'], ['recent','archive'], true)) return ['state'=>'unavailable'];
            $cohort = (int)$row['seen_generation'] < (int)$row['generation'] ? 'history' : $row['collection'];
            return ['state'=>'available','cohort'=>$cohort,'row'=>$row];
        } catch (PDOException) {
            return ['state'=>'unavailable'];
        }
    }

    /** Only the separately verified durable auto-created lead association; no inferred identity. */
    public function autoLeadId(string $externalId, bool $ready = false): ?int
    {
        if(!$ready||!preg_match('/^[1-9][0-9]{0,127}$/D',$externalId))return null;
        try{
            $q=$this->db->prepare('SELECT k.lead_id FROM office_twelvebuild_auto_lead_links k JOIN office_crm_leads l ON l.id=k.lead_id WHERE k.external_id=?');
            $q->execute([$externalId]);$id=filter_var($q->fetchColumn(),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            return $id===false?null:$id;
        }catch(PDOException){return null;}
    }

    /** Escaped internal detail view. No mutating controls or external document URLs. */
    public static function renderDetail(array $detail, string $backUrl): string
    {
        if (($detail['state']??null) !== 'available') return '<p class="mk-empty">12Build-aanvraag niet beschikbaar.</p>';
        $row = $detail['row'];
        $cohort = match ($detail['cohort']) {
            'recent'=>'Actueel', 'archive'=>'Archief', default=>'Eerder ontvangen historie',
        };
        $html='<p class="mk-actions"><a href="'.self::h($backUrl).'">Terug naar 12Build-aanvragen</a></p>'
            .'<section class="mk-panel" data-provider-detail="'.self::h($row['external_id']).'"><h2>'.self::h($row['project_name']).'</h2>'
            .'<p class="mk-note">Opgeslagen brongegevens; geen live weergave van 12Build.</p><dl class="mk-lead-meta">';
        foreach ([
            '12Build-referentie'=>$row['external_id'], 'Groep'=>$cohort, 'Aannemer'=>$row['contractor_name']??'Niet opgegeven',
            'KvK bronwaarde'=>$row['contractor_coc']??'Niet opgegeven', 'Bronstatus'=>$row['source_status'],
            'Bronrevisie'=>$row['source_last_updated'], 'Eerst gezien (UTC)'=>$row['first_seen_at'],
            'Laatst gezien (UTC)'=>$row['last_seen_at'], 'Laatste synchronisatie (UTC)'=>$row['last_success_at'],
        ] as $label=>$value) $html.='<div><dt>'.self::h($label).'</dt><dd>'.self::h($value).'</dd></div>';
        $lead=$detail['linked_lead']??null;
        $leadHtml=is_int($lead)&&$lead>0&&is_string($detail['lead_url']??null)
            ? '<p class="mk-actions"><a href="'.self::h($detail['lead_url']).'">Geregistreerde CRM-lead openen</a></p>'
            : '<p class="mk-note">Geen automatische leadkoppeling vastgesteld.</p>';
        require_once __DIR__.'/OfficeMarketingTwelveBuildDetails.php';
        return $html.'</dl>'.$leadHtml.'</section>'
            .OfficeMarketingTwelveBuildDetails::render($detail['source_detail']??['state'=>'unverified']);
    }

    private function state(): ?array
    {
        $row = $this->db->query('SELECT generation,last_success_at,recent_count,archive_count FROM office_twelvebuild_sync_state WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function render(array $data): string
    {
        $state = $data['state'] ?? 'unavailable';
        $html = '<section class="mk-panel" aria-labelledby="mk-twelvebuild-provider" data-provider-sync-state="'.self::h($state).'">'
            .'<h2 id="mk-twelvebuild-provider">Aanvragen rechtstreeks uit 12Build</h2>';
        if ($state !== 'synced') {
            $message = $state === 'not_synced'
                ? 'De opslag is voorbereid, maar er is nog geen geslaagde synchronisatie vastgelegd.'
                : 'De synchronisatiegegevens zijn nog niet beschikbaar.';
            return $html.'<p class="mk-empty">'.self::h($message).'</p></section>';
        }
        $counts = $data['counts'];
        $html .= '<p class="mk-note">Laatste geslaagde synchronisatie: '.self::h($data['last_success_at'])
            .' UTC. Dit is een opgeslagen momentopname, geen live verbindingscontrole.</p>'
            .'<p class="mk-note">Bronstatus en bronrevisie blijven behouden. Een aanvraag is nog geen CRM-lead.</p><div class="mk-kpis">';
        foreach (['current' => 'Unieke aanvragen laatste sync', 'recent' => 'Actueel', 'archive' => 'Archief',
            'history' => 'Eerder gezien, nu niet aangeleverd'] as $key => $label) {
            $html .= '<article class="mk-kpi" data-provider-metric="'.self::h($key).'"><span class="mk-kpi-label">'.self::h($label)
                .'</span><strong class="mk-kpi-value">'.number_format((int)$counts[$key], 0, ',', '.').'</strong></article>';
        }
        $html .= '</div></section>';
        $groups=['recent'=>'Actuele aanvragen','archive'=>'Archief 12Build','history'=>'Eerder ontvangen historie'];
        $filter=$data['filter']??null;
        $search='';$selected='all';
        if(is_array($filter)&&is_string($filter['url']??null)){
            $search=is_string($filter['search']??null)?$filter['search']:'';
            $selected=in_array($filter['cohort']??null,['all','recent','archive','history'],true)?$filter['cohort']:'all';
            $html.='<form class="mk-filters mk-provider-filters" method="get" action="'.self::h($filter['url']).'">'
                .'<label>Zoeken<input type="search" name="zoeken" maxlength="120" value="'.self::h($search).'" placeholder="Project, aannemer of referentie"></label>'
                .'<label>Groep<select name="groep">';
            foreach(['all'=>'Alle groepen']+$groups as $value=>$label)
                $html.='<option value="'.$value.'"'.($selected===$value?' selected':'').'>'.self::h($label).'</option>';
            $html.='</select></label><div class="mk-filter-actions"><button type="submit">Filteren</button><a href="'.self::h($filter['url']).'">Wissen</a></div></form>'
                .'<p class="mk-muted">Zoeken in maximaal 100 getoonde aanvragen per brongroep. De KPI’s tonen de volledige opgeslagen tellingen.</p>';
        }
        $html.='<div class="mk-provider-board'.($selected==='all'?'':' mk-provider-board-single').'" aria-label="Aanvragen per brongroep">';
        foreach ($groups as $key=>$title) {
            if($selected!=='all'&&$selected!==$key)continue;
            $rows = $data['groups'][$key] ?? [];
            $loaded=count($rows);
            if($search!=='')$rows=array_values(array_filter($rows,static function(array $row)use($search):bool{
                foreach(['project_name','contractor_name','external_id','contractor_coc','source_status'] as $field)
                    if(mb_stripos((string)($row[$field]??''),$search,0,'UTF-8')!==false)return true;
                return false;
            }));
            $html .= '<section class="mk-panel mk-intake mk-provider-column" data-provider-cohort="'.$key.'"><h2>'.self::h($title).' <span class="mk-badge">'.(int)$counts[$key].'</span></h2>';
            if($search!=='')$html.='<p class="mk-muted">'.count($rows).' treffers in '.$loaded.' geladen aanvragen.</p>';
            if ($key === 'history') $html .= '<p class="mk-muted">Niet teruggekomen in de laatste volledige synchronisatie; niet als actuele aanvraag geteld.</p>';
            if ($rows === []) {
                $html .= '<p class="mk-empty">'.($search!==''?'Geen treffers in de geladen aanvragen.':'Geen aanvragen in deze groep.').'</p></section>';
                continue;
            }
            if ((int)$counts[$key] > $loaded) {
                $html .= '<p class="mk-muted">De eerste '.$loaded.' van '.(int)$counts[$key].' aanvragen worden getoond.</p>';
            }
            $html .= '<ol class="mk-intake-list mk-provider-cards">';
            foreach ($rows as $row) {
                $html .= '<li data-provider-id="'.self::h($row['external_id']).'"><div class="mk-row-heading"><strong>'
                    .self::h($row['project_name']).'</strong><span class="mk-badge">#'.self::h($row['external_id']).'</span></div><dl class="mk-lead-meta">'
                    .'<div><dt>Aannemer</dt><dd>'.self::h($row['contractor_name'] ?? 'Niet opgegeven').'</dd></div>'
                    .'<div><dt>Bronstatus</dt><dd>'.self::h($row['source_status']).'</dd></div></dl>'
                    .'<p class="mk-actions"><a class="mk-link-button" href="?aanvraag='.rawurlencode((string)$row['external_id']).'">Aanvraag openen</a></p>'
                    .'<details class="mk-provider-secondary"><summary>Brongegevens en CRM-beoordeling</summary><dl class="mk-lead-meta">'
                    .'<div><dt>KvK bronwaarde</dt><dd>'.self::h($row['contractor_coc'] ?? 'Niet opgegeven').'</dd></div>'
                    .'<div><dt>Bronrevisie</dt><dd>'.self::h($row['source_last_updated']).'</dd></div>'
                    .'<div><dt>Eerst gezien (UTC)</dt><dd>'.self::h($row['first_seen_at']).'</dd></div></dl>'
                    .self::relation($data['relation_candidates']['12build:'.$row['external_id']] ?? ['state'=>'unavailable'])
                    .self::handoff($row,$key,$data['handoff']??null).'</details></li>';
            }
            $html .= '</ol></section>';
        }
        return $html.'</div>';
    }

    private static function handoff(array $row,string $group,mixed $options): string
    {
        if($group!=='recent')return '<p class="mk-note">Alleen actuele aanvragen kunnen worden overgedragen.</p>';
        if(!is_array($options)||!is_string($options['csrf']??null)||!is_string($options['url']??null)
            ||!is_array($options['disciplines']??null))return '<p class="mk-note">CRM-overdracht is nog niet vrijgegeven.</p>';
        require_once dirname(__DIR__).'/Integrations/TwelveBuild/OfficeTwelveBuildReviewHandoff.php';
        $hash=\Brebo\Office\Integrations\TwelveBuild\OfficeTwelveBuildReviewHandoff::fingerprint($row);
        $html='<form class="office-dossier-form" method="post" action="'.self::h($options['url']).'">'
            .'<input type="hidden" name="csrf" value="'.self::h($options['csrf']).'">'
            .'<input type="hidden" name="action" value="review_twelvebuild">'
            .'<input type="hidden" name="external_id" value="'.self::h($row['external_id']).'">'
            .'<input type="hidden" name="fingerprint" value="'.self::h($hash).'">'
            .'<fieldset><legend>Beoordelen voor CRM</legend>';
        foreach($options['disciplines'] as $code=>$label){
            $html.='<label><input type="checkbox" name="disciplines[]" value="'.self::h($code).'"> '.self::h($label).'</label>';
        }
        return $html.'<label><input type="checkbox" name="confirmed" value="yes" required> Aanvraag beoordeeld; geselecteerde disciplines zijn juist.</label>'
            .'<p class="mk-note">Registreert een bronaanvraag zonder automatische lead of relatietoewijzing. Koppel daarna gecontroleerd aan een bestaande CRM-lead.</p>'
            .'<button type="submit">Beoordeling vastleggen en naar CRM</button></fieldset></form>';
    }

    private static function relation(array $match): string
    {
        $label=match($match['state']??'unavailable') {
            'candidate'=>'Mogelijke CRM-relatie (exact KvK; nog te beoordelen): '.($match['display_name']??''),
            'ambiguous'=>'Meerdere CRM-relaties met dit KvK-nummer; handmatig beoordelen.',
            'inactive_or_noncompany'=>'CRM-relatie niet actief of geen bedrijfsrelatie; handmatig beoordelen.',
            'not_found'=>'Geen exacte KvK-match in CRM; handmatig beoordelen.',
            'invalid_or_missing'=>'Geen geldig achtcijferig KvK-nummer aangeleverd.',
            default=>'Relatieherkenning nog niet beschikbaar.',
        };
        return '<p class="mk-note" data-relation-state="'.self::h($match['state']??'unavailable').'">'.self::h($label).'</p>';
    }

    private static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
