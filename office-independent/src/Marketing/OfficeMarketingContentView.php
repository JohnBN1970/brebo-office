<?php
declare(strict_types=1);
namespace Brebo\Office\Marketing;

/** Form and catalogue for one editorial model shared by website, Ads and social. */
final class OfficeMarketingContentView
{
    public const TYPES = ['website' => 'Webtekst & SEO', 'website_project' => 'Websiteproject', 'google_ads' => 'Google Ads', 'social' => 'Social media', 'annual_plan' => 'Intern marketingjaarplan'];
    public const STATES = ['draft'=>'Concept', 'review'=>'Ter beoordeling', 'approved'=>'Inhoud goedgekeurd', 'archived'=>'Gearchiveerd'];

    public static function catalogue(array $data, array $options): string
    {
        $url = $options['url'];
        $section = $options['section'] ?? 'content';
        $html = '<div class="mk-actions mk-toolbar"><a class="mk-link-button" href="'.self::h($url('marketing/content/nieuw',
            $section === 'plan' ? ['type'=>'annual_plan'] : ($section === 'campaigns' ? ['type'=>'google_ads'] : ($section === 'projects' ? ['type'=>'website_project'] : [])))).'">Nieuw concept</a></div>';
        if (($options['storage_ready'] ?? false) !== true) {
            $html .= '<section class="mk-notice" role="status"><h2>Centrale conceptopslag nog niet beschikbaar</h2>'
                .'<p>De redactie, tekstcontrole, voorbeelden en downloaden zijn beschikbaar. Concepten worden nog niet centraal bewaard. Download het concept vóór het sluiten van de redactie.</p></section>';
        } elseif (($options['can_read'] ?? false) !== true) {
            $html .= '<section class="mk-notice" role="status"><h2>Toegang tot opgeslagen marketingconcepten ontbreekt</h2>'
                .'<p>Een Marketing-leesrecht is nodig om centrale concepten te openen. Een nieuw, onopgeslagen voorbeeld kan wel in de redactie worden uitgewerkt.</p></section>';
        }
        if ($section === 'plan') {
            $html .= '<section class="mk-panel"><h2>Strategie, budget en campagnekalender</h2><p>Beheer interne jaarplannen per merk. Een goedkeuring start geen advertentie-uitgaven en publiceert geen gegevens.</p></section>';
        }
        if ($section === 'campaigns') {
            $html .= '<section class="mk-panel"><h2>Van campagneidee naar publicatie</h2><p>Leg doelgroep, boodschap, kanaal en gewenste planning vast. Google Ads bevat zoekwoorden, regio, advertentieteksten en voorgenomen budget. Social media bevat het kanaal, bericht en beeldbeschrijving.</p>'
                .'<p class="mk-note">Google Ads- en socialmedia-accounts zijn nog niet aangesloten. Goedkeuring en een gewenste publicatiedatum plaatsen niets online en activeren geen budget.</p>'
                .'<a href="'.self::h($url('marketing/content/nieuw', ['type'=>'social'])).'">Nieuw socialmediabericht</a></section>';
        }
        if ($section === 'projects') {
            $html .= '<section class="mk-panel"><h2>Projectinformatie en openbare presentatie</h2>'
                .'<p>Office blijft de bron voor project, gebouw en documenten. Marketing beheert de openbare tekst, SEO en het publicatievoorstel. Alleen projecten waarvoor je toegang hebt staan hieronder.</p>'
                .'<p class="mk-note">De websitepublicatie is nog niet aangesloten. Inhoudelijke goedkeuring maakt een project niet openbaar. Beeld en toestemming moeten afzonderlijk worden gecontroleerd.</p>';
            $projects = $options['projects'] ?? [];
            if ($projects === []) $html .= '<p class="mk-empty">Geen toegankelijke projectkeuze beschikbaar.</p>';
            else {
                $html .= '<ol class="mk-editorial-list">';
                foreach ($projects as $project) {
                    $html .= '<li><div><strong>'.self::h($project['title']).'</strong><p class="mk-note">'.self::h($project['code']).'</p></div><div class="mk-actions">'
                        .'<a href="'.self::h($url('projecten/detail', ['id'=>(int)$project['id']])).'">Projectdossier</a>'
                        .'<a href="'.self::h($url('marketing/content/nieuw', ['type'=>'website_project','project'=>(int)$project['id']])).'">Publicatieconcept</a></div></li>';
                }
                $html .= '</ol>';
            }
            $html .= '</section>';
        }
        $items = array_filter($data['items'] ?? [], static fn(array $row): bool => match ($section) {
            'campaigns' => in_array($row['draft']['content_type'], ['google_ads','social'], true),
            'projects' => $row['draft']['content_type'] === 'website_project',
            'plan' => $row['draft']['content_type'] === 'annual_plan',
            default => $row['draft']['content_type'] !== 'annual_plan',
        });
        if (($options['storage_ready'] ?? false) === true && ($options['can_read'] ?? false) === true) {
            $html .= '<section class="mk-panel"><h2>Opgeslagen concepten</h2>';
            if ($items === []) $html .= '<p class="mk-empty">Er zijn nog geen concepten in dit onderdeel.</p>';
            else {
                $html .= '<ol class="mk-editorial-list">';
                foreach ($items as $item) {
                    $draft = $item['draft'];
                    $html .= '<li><div><a href="'.self::h($url('marketing/content/bewerken', ['id'=>$item['content_id']])).'"><strong>'.self::h($draft['title'] ?: 'Concept zonder titel').'</strong></a>'
                        .'<p class="mk-note">'.self::h(self::TYPES[$draft['content_type']]).' · '.self::h(self::STATES[$item['state']]).' · revisie '.(int)$item['revision'].'</p>'
                        .'<p class="mk-note">'.self::h($draft['content_type']==='annual_plan' ? $draft['plan_brand'].' · '.$draft['plan_year'] : ($draft['campaign'] === '' ? 'Geen campagne gekozen' : $draft['campaign'])).'</p></div>'
                        .'<span class="mk-badge">'.($draft['content_type']==='annual_plan'?'Intern plan':'Niet gepubliceerd vanuit CompanyControl').'</span></li>';
                }
                $html .= '</ol>';
            }
            if (($data['limited'] ?? false) === true) $html .= '<p class="mk-note">De tweehonderd meest recent gewijzigde concepten zijn geselecteerd. Alleen toegankelijke dossiers worden getoond.</p>';
            $html .= '</section>';
        }
        return $html;
    }

    public static function editor(array $draft, array $options): string
    {
        $url = $options['url'];
        $saved = $options['saved'] ?? null;
        $isSaved = is_array($saved);
        $isPlan = ($draft['content_type'] ?? '') === 'annual_plan';
        $state = $saved['state'] ?? 'draft';
        $conflict = ($options['revision_conflict'] ?? false) === true;
        $unsaved = ($options['has_unsaved_changes'] ?? false) === true;
        $expected = (int)($options['expected_revision'] ?? ($saved['revision'] ?? 0));
        $locked = !$conflict && (in_array($state, ['review','archived'], true) || ($isSaved && !($options['can_edit'] ?? false)));
        $html = '';
        if (($options['error'] ?? '') !== '') $html .= '<div class="mk-notice mk-error" role="alert">'.self::h($options['error']).'</div>';
        if (($options['message'] ?? '') !== '') $html .= '<div class="mk-notice" role="status">'.self::h($options['message']).'</div>';
        $statusTitle = $conflict || $unsaved ? 'Onopgeslagen wijzigingen · gebaseerd op revisie '.$expected
            : ($isSaved ? self::STATES[$state].' · revisie '.$saved['revision'] : 'Onopgeslagen concept');
        $statusText = $conflict || $unsaved ? 'De getoonde invoer wijkt af van de centraal opgeslagen inhoud. Beoordelen kan alleen vanuit een exact opgeslagen revisie.'
            : ($isSaved ? 'Deze inhoud is centraal opgeslagen. De revisie bepaalt welke tekst ter beoordeling of goedgekeurd is.'
                : 'Werk de tekst uit, bekijk het voorbeeld en download het concept. Sluiten of herladen bewaart dit concept niet.');
        $html .= '<section class="mk-panel mk-content-status"><h2>'.self::h($statusTitle).'</h2><p>'.self::h($statusText).'</p>'
            .'<p class="mk-note">Publicatie naar de website, Google Ads en social media is nog niet aangesloten. Gewenste planning en budgetten zijn redactionele voorstellen.</p>'
            .(($conflict || $unsaved) && $isSaved ? '<a href="'.self::h($url('marketing/content/bewerken', ['id'=>$saved['content_id']])).'">Laatste opgeslagen revisie openen</a>' : '').'</section>';
        if (!($options['storage_ready'] ?? false)) $html .= '<p class="mk-notice">Centrale opslag is nog niet geactiveerd. Download het concept om de invoer te bewaren.</p>';
        elseif (!($options['can_edit'] ?? false)) $html .= '<p class="mk-notice">Voor centraal opslaan is een Marketing-bewerkrecht nodig.</p>';
        if (!$isSaved) {
            $html .= '<details class="mk-panel"><summary>Eerder gedownload concept openen</summary>'
                .'<form method="post" enctype="multipart/form-data" action="'.self::h($options['action_url']).'" class="mk-import-form">'
                .'<input type="hidden" name="csrf" value="'.self::h($options['csrf']).'"><input type="hidden" name="content_id" value="'.self::h($options['content_id']).'">'
                .'<input type="hidden" name="expected_revision" value="0"><label class="mk-field">CompanyControl-conceptbestand<input type="file" name="draft_file" accept=".json,application/json" required></label>'
                .'<button type="submit" name="action" value="import">Conceptbestand openen</button><p class="mk-note">De inhoud opent als nieuw concept. Dit vervangt de huidige invoer en neemt geen goedkeuring over.</p></form></details>';
        }
        $html .= '<form method="post" action="'.self::h($options['action_url']).'" class="mk-editor-form" data-marketing-editor>'
            .'<input type="hidden" name="csrf" value="'.self::h($options['csrf']).'">'
            .'<input type="hidden" name="content_id" value="'.self::h($options['content_id']).'">'
            .'<input type="hidden" name="expected_revision" value="'.$expected.'">'
            ;
        if ($isPlan) {
            $html .= '<input type="hidden" name="content_type" value="annual_plan"><fieldset class="mk-panel"'.($locked ? ' disabled' : '').'><legend>Merk en strategie</legend><div class="mk-editor-grid">'
                .self::input('title','Interne titel',$draft['title'],160)
                .self::input('plan_brand','Merk',$draft['plan_brand']??'',120)
                .self::input('plan_year','Planjaar',$draft['plan_year']??'',4)
                .self::textarea('audience','Doelgroep',$draft['audience'],1000,3)
                .self::textarea('goal','Doelstellingen',$draft['goal'],1000,3)
                .self::textarea('body','Positionering en uitvoering',$draft['body'],20000,8,'Ook showroom, buitenreclame en werving.',true)
                .self::textarea('plan_kpis','KPI’s en meetafspraken',$draft['plan_kpis']??'',6000,5,'Noteer streefwaarde, meetfrequentie en eigenaar.',true)
                .self::textarea('plan_channels','Kanaal- en contentstrategie',$draft['plan_channels']??'',12000,8,'Website, SEO, SEA, social, beeldbank en publicatieplanning.',true)
                .self::textarea('plan_owners','Verantwoordelijkheden',$draft['plan_owners']??'',6000,5,'Leg eigenaren en besluitmomenten vast.',true)
                .self::textarea('source_facts','Interne bronfeiten en aannames',$draft['source_facts'],12000,4,'Uitsluitend intern.',true)
                .self::input('source_reference','Interne bronverwijzing',$draft['source_reference'],500)
                .'</div></fieldset><fieldset class="mk-panel"'.($locked?' disabled':'').'><legend>Begroting en campagnekalender</legend><div class="mk-editor-grid">'
                .self::textarea('plan_budget','Begrotingsregels (€ excl. btw)',$draft['plan_budget']??'',12000,8,'Per regel: media of werkzaamheden | omschrijving | eurobedrag. Bijvoorbeeld media | Zoekadvertenties | 1250,50',true)
                .self::textarea('plan_campaigns','Campagneperiodes en mediatoewijzing',$draft['plan_campaigns']??'',12000,8,'Per regel: JJJJ-MM-DD | JJJJ-MM-DD | naam | eurobedrag | toelichting. Optioneel zesde veld: bestaand intake-campagne-ID (geen Google Ads-ID). Alleen bedragen binnen het planjaar.',true)
                .'</div></fieldset>';
        } else {
            $html .= '<fieldset class="mk-panel"'.($locked ? ' disabled' : '').'><legend>Onderwerp en doel</legend><div class="mk-editor-grid">'
            .self::select('content_type', 'Soort content', array_diff_key(self::TYPES,['annual_plan'=>true]), $draft['content_type'])
            .self::input('title', 'Interne titel', $draft['title'], 160, 'text', 'Een herkenbare naam voor dit concept.')
            .self::input('campaign', 'Campagne in CRM', $draft['campaign'], 255, 'text', 'Gebruik dezelfde campagnenaam bij de lead. Dit is geen Google Ads-campagne-ID.')
            .self::projectSelect($draft, $options)
            .self::textarea('audience', 'Doelgroep', $draft['audience'], 1000, 3)
            .self::textarea('goal', 'Doel en gewenste actie', $draft['goal'], 1000, 3)
            .'</div></fieldset><fieldset class="mk-panel"'.($locked ? ' disabled' : '').'><legend>Feiten en schrijfopdracht</legend><div class="mk-editor-grid">'
            .self::textarea('source_facts', 'Feiten voor de tekst', $draft['source_facts'], 12000, 6, 'Vermeld alleen gecontroleerde informatie die voor deze publicatie gebruikt mag worden.', true)
            .self::input('source_reference', 'Bron of goedgekeurde referentie', $draft['source_reference'], 500)
            .self::textarea('instruction', 'Opdracht voor AI', $draft['instruction'], 2000, 3, 'Bijvoorbeeld: schrijf helder voor een VvE-bestuur, met een uitnodiging voor een opname.')
            .'</div></fieldset><fieldset class="mk-panel" data-content-section="website website_project"'.($locked ? ' disabled' : '').'><legend>Webtekst en SEO</legend><div class="mk-editor-grid">'
            .self::input('seo_title', 'SEO-titel', $draft['seo_title'], 200)
            .self::input('page_slug', 'Gewenst paginapad', $draft['page_slug'], 150, 'text', 'Bijvoorbeeld /projecten/gevelonderhoud. Dit maakt geen websitepagina aan.')
            .self::textarea('meta_description', 'Zoekresultaatbeschrijving', $draft['meta_description'], 500, 3, 'Een redactionele beschrijving; de zoekmachine kan een andere tekst tonen.', true)
            .'</div></fieldset><fieldset class="mk-panel" data-content-section="google_ads"'.($locked ? ' disabled' : '').'><legend>Google Ads — campagnevoorstel</legend><div class="mk-editor-grid">'
            .self::textarea('headlines', 'Advertentiekoppen', implode("\n", $draft['headlines']), 1000, 6, 'Eén kop per regel. Voor beoordeling: 3 tot 15 koppen, maximaal 30 tekens per kop.')
            .self::textarea('descriptions', 'Advertentiebeschrijvingen', implode("\n", $draft['descriptions']), 1000, 6, 'Eén beschrijving per regel. Voor beoordeling: 2 tot 4 beschrijvingen, maximaal 90 tekens per regel.')
            .self::textarea('keywords', 'Voorgestelde zoekwoorden', $draft['keywords'], 3000, 4)
            .self::textarea('negative_keywords', 'Uit te sluiten zoekwoorden', $draft['negative_keywords'], 3000, 4)
            .self::input('region', 'Doelregio', $draft['region'], 255)
            .self::input('budget_daily_eur', 'Voorgesteld gemiddeld dagbudget (€)', $draft['budget_daily_eur'], 15, 'text', 'Een gemiddeld dagbudget is geen harde daglimiet. Dit bedrag is nog niet actief.')
            .self::input('budget_cap_eur', 'Interne budgetgrens voor de campagne (€)', $draft['budget_cap_eur'], 15, 'text', 'Een interne planningsgrens; deze wordt nog niet technisch bewaakt in Google Ads.')
            .self::input('start_date', 'Gewenste startdatum', $draft['start_date'], 10, 'date')
            .self::input('end_date', 'Gewenste einddatum', $draft['end_date'], 10, 'date')
            .'</div></fieldset><fieldset class="mk-panel" data-content-section="social"'.($locked ? ' disabled' : '').'><legend>Social media — berichtvoorstel</legend><div class="mk-editor-grid">'
            .self::select('social_platform', 'Kanaal', ['linkedin'=>'LinkedIn','facebook'=>'Facebook','instagram'=>'Instagram'], $draft['social_platform'])
            .self::input('scheduled_at', 'Gewenst publicatiemoment', $draft['scheduled_at'], 16, 'datetime-local', 'Tijdzone Amsterdam. Een gewenste datum is geen ingeplande externe publicatie.')
            .'</div></fieldset><fieldset class="mk-panel"'.($locked ? ' disabled' : '').'><legend>Tekst, bestemming en beeld</legend><div class="mk-editor-grid">'
            .self::textarea('body', 'Webtekst of bericht', $draft['body'], 20000, 12, 'Gebruik gewone tekst. Het voorbeeld voert geen HTML uit.', true)
            .self::input('landing_url', 'Landingspagina (https)', $draft['landing_url'], 2000, 'url')
            .self::input('cta', 'Oproep tot actie', $draft['cta'], 120)
            .self::input('media_reference', 'Beeldreferentie in het dossier', $draft['media_reference'], 500, 'text', 'Leg vast welk beeld beoordeeld moet worden. Het bestand wordt niet openbaar gemaakt.')
            .self::textarea('alt_text', 'Beschrijving van het beeld', $draft['alt_text'], 500, 3)
            .'</div></fieldset>';
        }
        if (!$locked) {
            $html .= '<div class="mk-editor-actions"><button type="submit" name="action" value="preview">Voorbeeld en tekstcontrole</button>'
                .'<button type="submit" name="action" value="export">Concept downloaden</button>'
                .($isPlan ? '' : '<button type="submit" name="action" value="prompt">AI-opdracht tonen</button>');
            if (($options['can_save'] ?? false) === true) $html .= '<button type="submit" name="action" value="save">Concept opslaan</button>';
            $html .= '</div>';
            if (!$isPlan) $html .= '<div class="mk-ai-control"><label><input type="checkbox" name="ai_context_confirmed" value="yes"> De ingevulde feiten mogen voor dit AI-voorstel worden gebruikt.</label>'
                .'<button type="submit" name="action" value="ai"'.(($options['ai_ready'] ?? false) ? '' : ' disabled').'>AI-voorstel maken</button>'
                .'<p class="mk-note">'.(($options['ai_ready'] ?? false) ? 'AI levert een voorstel ter beoordeling. Neem de gewenste tekst zelf over; opslaan en goedkeuren blijven afzonderlijke acties.'
                    : 'De AI-koppeling voor Marketing is nog niet vrijgegeven. De schrijfopdracht en redactie zijn wel bruikbaar.').'</p></div>';
        }
        $html .= '</form>';
        if ($isSaved && !$conflict && !$unsaved) {
            $html .= '<section class="mk-panel"><h2>Beoordeling van deze revisie</h2>';
            $actions = [];
            if (($options['can_edit'] ?? false) && $state === 'draft') $actions['submit'] = 'Ter beoordeling aanbieden';
            if (($options['can_review'] ?? false) && $state === 'review') {
                if ($saved['content_author_id'] !== ($options['actor'] ?? '')) $actions['approve'] = 'Deze inhoud goedkeuren';
                $actions['return'] = 'Terug naar de redactie';
            }
            if (($options['can_edit'] ?? false) && in_array($state, ['draft','approved'], true)) $actions['archive'] = 'Concept archiveren';
            if ($actions !== []) {
                $html .= '<form method="post" action="'.self::h($options['action_url']).'" class="mk-review-form"><input type="hidden" name="csrf" value="'.self::h($options['csrf']).'">'
                    .'<input type="hidden" name="content_id" value="'.self::h($saved['content_id']).'"><input type="hidden" name="expected_revision" value="'.(int)$saved['revision'].'">'
                    .'<input type="hidden" name="review_hash" value="'.self::h($saved['content_hash']).'">'
                    .self::textarea('note', 'Toelichting bij beoordeling', '', 1000, 3, 'Verplicht bij terugsturen naar de redactie.').'<div class="mk-actions">';
                foreach ($actions as $action => $label) $html .= '<button name="action" value="'.$action.'" type="submit">'.self::h($label).'</button>';
                $html .= '</div></form>';
            }
            if ($state === 'approved' && !$isPlan) {
                $html .= '<p>Een nieuwe tekstwijziging maakt een nieuwe conceptrevisie en vervangt de huidige goedkeuring.</p><div class="mk-actions">';
                foreach (array_diff_key(self::TYPES,['annual_plan'=>true]) as $type => $label) $html .= '<a href="'.self::h($url('marketing/content/nieuw', ['type'=>$type,'bron'=>$saved['content_id'],'revisie'=>$saved['revision']])).'">Hergebruik voor '.self::h($label).'</a>';
                $html .= '</div>';
            }
            $html .= '</section>';
        }
        if (($options['prompt'] ?? '') !== '') $html .= '<section class="mk-panel"><h2>AI-schrijfopdracht</h2><textarea class="mk-prompt" readonly rows="12" aria-label="AI-schrijfopdracht">'.self::h($options['prompt']).'</textarea><p class="mk-note">Dit is de opdrachttekst, geen door AI gegenereerd voorstel.</p></section>';
        if (($options['proposal'] ?? '') !== '') $html .= '<section class="mk-panel"><h2>AI-voorstel ter beoordeling</h2><div class="mk-preview-copy">'.nl2br(self::h($options['proposal'])).'</div><p class="mk-note">Controleer feiten en toon voordat je tekst overneemt. Er is niets opgeslagen of gepubliceerd.</p></section>';
        $html .= OfficeMarketingContentPreview::render($draft, ['url'=>$url,'plan_results'=>$options['plan_results']??null]);
        if (($options['history'] ?? []) !== []) {
            $html .= '<details class="mk-panel"><summary>Wijzigingshistorie</summary><ol class="mk-history">';
            foreach ($options['history'] as $row) $html .= '<li>Revisie '.(int)$row['revision'].' · '.self::h(self::STATES[$row['state']]).' · '.self::h($row['created_at']).' UTC · gebruiker '.self::h($row['actor_id']).($row['note'] !== '' ? ' · '.self::h($row['note']) : '').'</li>';
            $html .= '</ol></details>';
        }
        return $html;
    }

    private static function input(string $name, string $label, mixed $value, int $max, string $type = 'text', string $hint = ''): string
    {
        return '<label class="mk-field">'.self::h($label).'<input name="'.$name.'" type="'.$type.'" maxlength="'.$max.'" value="'.self::h($value).'">'.($hint !== '' ? '<small>'.self::h($hint).'</small>' : '').'</label>';
    }

    private static function textarea(string $name, string $label, string $value, int $max, int $rows, string $hint = '', bool $wide = false): string
    {
        return '<label class="mk-field'.($wide ? ' mk-field-wide' : '').'">'.self::h($label).'<textarea name="'.$name.'" maxlength="'.$max.'" rows="'.$rows.'">'.self::h($value).'</textarea>'.($hint !== '' ? '<small>'.self::h($hint).'</small>' : '').'</label>';
    }

    private static function select(string $name, string $label, array $options, string $selected): string
    {
        $html = '<label class="mk-field">'.self::h($label).'<select name="'.$name.'">';
        foreach ($options as $value => $text) $html .= '<option value="'.self::h($value).'"'.((string)$value === $selected ? ' selected' : '').'>'.self::h($text).'</option>';
        return $html.'</select></label>';
    }

    private static function projectSelect(array $draft, array $options): string
    {
        $projects = ['' => 'Geen projectkoppeling'];
        foreach ($options['projects'] ?? [] as $project) $projects[(string)$project['id']] = $project['code'].' · '.$project['title'];
        if ($draft['project_id'] !== null && !array_key_exists((string)$draft['project_id'], $projects)) $projects[(string)$draft['project_id']] = 'Gekoppeld project #'.$draft['project_id'];
        return self::select('project_id', 'Bestaand Office-project', $projects, $draft['project_id'] === null ? '' : (string)$draft['project_id']);
    }

    private static function h(mixed $value): string { return OfficeMarketingLayout::h($value); }
}
