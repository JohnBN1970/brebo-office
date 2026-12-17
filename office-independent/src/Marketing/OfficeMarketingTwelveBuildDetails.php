<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

use Brebo\Office\Integrations\TwelveBuild\TwelveBuildDetailMapping;
use PDO;

/** Only the existing Marketing-authorized detail controller can request this read projection. */
final class OfficeMarketingTwelveBuildDetails
{
    public function __construct(private readonly PDO $db){}

    public function snapshot(array $source,bool $ready=false): array
    {
        if(!$ready)return ['state'=>'unverified'];
        try{
            $id=$source['external_id']??null;
            if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,127}$/D',$id))return ['state'=>'unavailable'];
            $q=$this->db->prepare('SELECT i.external_id,i.source_last_updated,i.collection,i.seen_generation,s.generation,
                d.external_id AS detail_id,d.source_last_updated AS detail_revision,d.source_collection,d.seen_generation AS detail_generation,
                d.fetched_at,d.payload_json FROM office_twelvebuild_invitations i
                JOIN office_twelvebuild_sync_state s ON s.id=1 LEFT JOIN office_twelvebuild_details d ON d.external_id=i.external_id
                WHERE i.external_id=?');
            $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||$row['external_id']!==$id
                ||$row['source_last_updated']!==$source['source_last_updated']||$row['collection']!==$source['collection']
                ||(string)$row['seen_generation']!==(string)$source['seen_generation']||(string)$row['generation']!==(string)$source['generation'])
                return ['state'=>'stale'];
            if($row['detail_id']===null)return ['state'=>'not_synced'];
            if($row['detail_id']!==$id||$row['detail_revision']!==$row['source_last_updated']||$row['source_collection']!==$row['collection']
                ||(int)$row['detail_generation']<1||(int)$row['detail_generation']>(int)$row['seen_generation'])return ['state'=>'stale'];
            if(!is_string($row['fetched_at'])||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$row['fetched_at'])
                ||!is_string($row['payload_json']))return ['state'=>'unavailable'];
            require_once dirname(__DIR__).'/Integrations/TwelveBuild/TwelveBuildDetailMapping.php';
            $data=TwelveBuildDetailMapping::decode($row['payload_json']);
            if($data['invitation']['id']!==$id||$data['invitation']['lastUpdated']!==$row['source_last_updated'])
                return ['state'=>'unavailable'];
            return ['state'=>'available','fetched_at'=>$row['fetched_at'],'payload'=>$data];
        }catch(\Throwable){return ['state'=>'unavailable'];}
    }

    private static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }

    private static function display(mixed $value): string
    {
        return self::h($value===null||$value===''?'Niet opgegeven':$value);
    }

    private static function date(?string $value): string
    {
        if($value===null||$value==='0')return 'Niet opgegeven';
        $int=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>253402300799]]);
        return $int===false?'Bronwaarde: '.$value:gmdate('d-m-Y H:i',$int).' UTC';
    }

    private static function fields(array $fields): string
    {
        $html='<dl class="mk-lead-meta">';
        foreach($fields as $label=>$value)$html.='<div><dt>'.self::h($label).'</dt><dd>'.self::display($value).'</dd></div>';
        return $html.'</dl>';
    }

    /** Group by actual stored file extension, never by an unverified provider path. */
    private static function documents(array $docs, ?callable $fileUrl=null): string
    {
        if($docs===[])return '<p class="mk-empty">Geen bestanden aangeleverd bij deze leesproef.</p>';
        $groups=[];
        foreach($docs as $doc){
            $extension=strtolower(ltrim((string)($doc['extension']??''),'.'));
            $key=preg_match('/^[a-z0-9]{1,12}$/D',$extension)?strtoupper($extension):'Onbekend bestandstype';
            $groups[$key][]=$doc;
        }
        ksort($groups,SORT_NATURAL|SORT_FLAG_CASE);
        require_once dirname(__DIR__).'/Integrations/TwelveBuild/TwelveBuildDocumentSelection.php';
        $html='<div class="mk-provider-folders">';
        foreach($groups as $extension=>$files){
            $html.='<details class="mk-provider-folder" data-document-group="'.self::h($extension).'">'
                .'<summary><strong>'.self::h($extension).'</strong><span>'.count($files).' bestanden</span></summary>'
                .'<div class="mk-provider-table-wrap" tabindex="0" role="region" aria-label="'.self::h($extension).' bestanden">'
                .'<table class="mk-provider-table"><thead><tr><th scope="col">Bestandsnaam</th><th scope="col">Brontype</th>'
                .'<th scope="col">Omvang (bronwaarde)</th><th scope="col">Bestand</th></tr></thead><tbody>';
            foreach($files as $doc){
                $html.='<tr data-provider-document-id="'.self::h($doc['id']).'"><th scope="row">'.self::h($doc['name']).'</th>'
                    .'<td>'.self::display($doc['type']).'</td><td>'.self::display($doc['size']).'</td><td>';
                if($fileUrl!==null&&\Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection::eligible($doc)){
                    $label=\Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection::pdf($doc)?'PDF openen':'Bestand downloaden';
                    $html.='<a href="'.self::h($fileUrl($doc)).'" aria-label="'.self::h($label.' – '.$doc['name']).'">'.self::h($label).'</a>';
                }elseif($fileUrl!==null){
                    $html.='<span class="mk-muted">Niet ondersteund</span>';
                }else{
                    $html.='<span class="mk-muted">Nog niet vrijgegeven</span>';
                }
                $html.='</td></tr>';
            }
            $html.='</tbody></table></div></details>';
        }
        return $html.'</div>';
    }

    /** Project context from the same validated snapshot, without rendering documents. */
    public static function renderProject(array $data, bool $leadView=false): string
    {
        $state=$data['state']??'unavailable';
        $html='<section'.($leadView?'':' id="mk-provider-project"').' class="mk-panel" data-project-state="'.self::h($state).'"><h2>Project- en aanvraaggegevens</h2>';
        if($state!=='available'){
            $message=match($state){
                'unverified'=>'De brongegevens zijn nog niet geverifieerd.',
                'not_synced'=>'De projectgegevens zijn nog niet opgehaald bij 12Build.',
                'stale'=>'De aanvraag is gewijzigd. Wacht op actualisering van de projectgegevens.',
                default=>'De projectgegevens zijn tijdelijk niet beschikbaar.',
            };
            return $html.'<p class="mk-empty">'.self::h($message).'</p></section>';
        }
        $invitation=$data['payload']['invitation'];$project=$invitation['project'];$contractor=$invitation['contractor'];
        $html.='<p class="mk-note">Laatste detailophaling: '
            .self::h($data['fetched_at']).' UTC. Opgeslagen leesmoment, geen live verbindingscontrole.</p>'
            .self::fields(['Opdrachtgever'=>$project['client'],'Projectnaam'=>$project['name'],'Projectnummer'=>$project['number'],
                'Projectadres'=>$project['address'],'Postcode'=>$project['zip'],'Plaats'=>$project['city'],'Land'=>$project['countryCode'],
                'Werkpakket'=>$invitation['messageGroup'],'Fase'=>$invitation['phase'],'Status (12Build)'=>$invitation['status'],
                'Deadline'=>self::date($invitation['deadlineDate']),'Reden / broninformatie'=>$invitation['reason'],
                'Geplande start'=>$project['plannedStart'],'Geplande oplevering'=>$project['plannedComplete'],'Projectmanager'=>$project['manager'],
                'Architect'=>$project['architect'],'Constructeur'=>$project['constructor'],'Calculator'=>$project['calculator'],
                'Inkoper'=>$project['purchaser'],'Planner'=>$project['planner'],'Sector'=>$project['buildingSector'],
                'Activiteit'=>$project['buildingActivity'],'Functie'=>$project['buildingFunction']])
            .'<details class="office-form-optional mk-provider-secondary"'.($leadView?' open':'').'><summary>Aannemer (bron)</summary>'.self::fields(['Naam'=>$contractor['name'],'KvK'=>$contractor['cocNumber'],'Telefoon'=>$contractor['phone'],
                'Website'=>$contractor['website'],'Adres'=>$contractor['address'],'Postcode'=>$contractor['zip'],'Plaats'=>$contractor['city'],
                'Land'=>$contractor['countryCode']]).'</details>';
        if($leadView){
            // A message sender is a source contact, not necessarily the client or verified CRM contact.
            $contacts=[];
            foreach($data['payload']['communication'] as $message){
                $sender=$message['sender'];
                if(!array_filter($sender,static fn($value):bool=>is_string($value)&&trim($value)!==''))continue;
                $fields=['Bedrijf'=>$message['companyName'],'Afzender'=>$sender['contactName'],'E-mail'=>$sender['email'],
                    'Telefoon'=>$sender['phone'],'Mobiel'=>$sender['mobile']];
                $contacts[serialize($fields)]=$fields;
            }
            if($contacts!==[]){
                $html.='<details class="office-form-optional mk-provider-secondary" open><summary>Contactpersonen uit correspondentie ('.count($contacts).')</summary>';
                foreach($contacts as $fields)$html.=self::fields($fields);
                $html.='</details>';
            }
        }
        return $html.'</section>';
    }

    public static function render(array $data, bool $documentsOnly=false): string
    {
        $state=$data['state']??'unavailable';
        if($state!=='available'){
            $message=match($state){
                'unverified'=>'De documenten zijn nog niet opgehaald. Beschikbaarheid en download zijn nog niet geverifieerd; dit betekent niet dat er geen bijlagen zijn.',
                'not_synced'=>'De documentlijst en correspondentie zijn nog niet opgehaald.',
                'stale'=>'De brongegevens zijn gewijzigd. Wacht op actualisering van de documentlijst en correspondentie.',
                default=>'De detailgegevens zijn tijdelijk niet beschikbaar.',
            };
            return '<section class="mk-panel" data-documents-state="'.self::h($state).'"><h2>Projectdocumenten en bijlagen</h2>'
                .'<p class="mk-empty">'.self::h($message).'</p></section><section class="mk-panel" data-communication-state="'.self::h($state).'">'
                .'<h2>Correspondentie</h2><p class="mk-empty">'.self::h($message).'</p></section>';
        }
        $payload=$data['payload'];
        $fileUrl=is_callable($data['file_url']??null)?$data['file_url']:null;
        $html='';
        if (!$documentsOnly) $html='<nav class="mk-actions mk-provider-detail-nav" aria-label="Aanvraagonderdelen"><a href="#mk-provider-project">Projectgegevens</a><a href="#mk-provider-documents">Documenten ('.count($payload['documents']).')</a><a href="#mk-provider-communication">Correspondentie ('.count($payload['communication']).')</a></nav>'
            .self::renderProject($data);
        $html.='<section'.($documentsOnly?'':' id="mk-provider-documents"').' class="mk-panel mk-intake" data-documents-state="available"><h2>Projectdocumenten ('.count($payload['documents']).')</h2>'
            .'<p class="mk-note">Open een bestandsgroep om de documenten te zien. Gegroepeerd op opgeslagen bestandstype; bronmappen en bestandsdatums zijn nog niet geverifieerd. Bestandsinhoud wordt niet permanent gekopieerd. '
            .($fileUrl!==null?'Openen haalt het bestand uitsluitend op ter inzage.':'Openen volgt na verificatie van de downloadroute.').'</p>'
            .self::documents($payload['documents'],$fileUrl).'</section>';
        $html.='<section'.($documentsOnly?'':' id="mk-provider-communication"').' class="mk-panel mk-intake" data-communication-state="available"><h2>Correspondentie ('.count($payload['communication']).')</h2>';
        if($payload['communication']===[])return $html.'<p class="mk-empty">Geen berichten aangeleverd.</p></section>';
        foreach($payload['communication'] as $message){
            $sender=$message['sender'];
            $html.='<details class="office-form-optional" data-provider-message-id="'.self::h($message['id']).'"><summary>'
                .self::display($message['subject']).' · '.self::h(self::date($message['dateSent'])).'</summary>'
                .self::fields(['Type'=>$message['type'],'Subtype'=>$message['subType'],'Bedrijf'=>$message['companyName'],
                    'Afzender'=>$sender['contactName'],'E-mail'=>$sender['email'],'Telefoon'=>$sender['phone'],'Mobiel'=>$sender['mobile'],
                    'Deadline'=>self::date($message['deadlineDate'])])
                .'<h3>Bericht</h3><p>'.nl2br(self::display($message['description']),false).'</p>'
                .'<h3>Werkpakketbeschrijving</h3><p>'.nl2br(self::display($message['messageGroupDescription']),false).'</p>'
                .'<h3>Bijlagen ('.count($message['attachments']).')</h3>'.self::documents($message['attachments'],$fileUrl).'</details>';
        }
        return $html.'</section>';
    }
}
