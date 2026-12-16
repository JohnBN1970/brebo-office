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

    private static function documents(array $docs, ?callable $fileUrl=null): string
    {
        if($docs===[])return '<p class="mk-empty">Geen bestanden aangeleverd bij deze leesproef.</p>';
        $html='<ol class="mk-intake-list">';
        foreach($docs as $doc){
            $html.='<li data-provider-document-id="'.self::h($doc['id']).'"><div class="mk-row-heading"><strong>'
                .self::h($doc['name']).'</strong><span>'.self::display($doc['extension']).'</span></div>'
                .self::fields(['Type'=>$doc['type'],'Omvang (bronwaarde)'=>$doc['size']]);
            if($fileUrl!==null){
                require_once dirname(__DIR__).'/Integrations/TwelveBuild/TwelveBuildDocumentSelection.php';
                if(\Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection::eligible($doc)){
                    $label=\Brebo\Office\Integrations\TwelveBuild\TwelveBuildDocumentSelection::pdf($doc)?'PDF openen':'Bestand downloaden';
                    $html.='<p class="mk-actions"><a href="'.self::h($fileUrl($doc)).'">'.self::h($label).'</a></p>';
                }else $html.='<p class="mk-note">Bestandstype of omvang niet ondersteund voor veilig openen.</p>';
            }else $html.='<p class="mk-note">Bestandsinhoud nog niet vrijgegeven voor openen.</p>';
            $html.='</li>';
        }
        return $html.'</ol>';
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
        $payload=$data['payload'];$invitation=$payload['invitation'];$project=$invitation['project'];$contractor=$invitation['contractor'];
        $fileUrl=is_callable($data['file_url']??null)?$data['file_url']:null;
        $html='';
        if (!$documentsOnly) $html='<section class="mk-panel"><h2>Project- en aanvraaggegevens</h2><p class="mk-note">Laatste detailophaling: '
            .self::h($data['fetched_at']).' UTC. Opgeslagen leesmoment, geen live verbindingscontrole.</p>'
            .self::fields(['Werkpakket'=>$invitation['messageGroup'],'Fase'=>$invitation['phase'],'Deadline'=>self::date($invitation['deadlineDate']),
                'Reden / broninformatie'=>$invitation['reason'],'Projectnummer'=>$project['number'],'Geplande start'=>$project['plannedStart'],
                'Geplande oplevering'=>$project['plannedComplete'],'Opdrachtgever'=>$project['client'],'Projectmanager'=>$project['manager'],
                'Architect'=>$project['architect'],'Constructeur'=>$project['constructor'],'Calculator'=>$project['calculator'],
                'Inkoper'=>$project['purchaser'],'Planner'=>$project['planner'],'Sector'=>$project['buildingSector'],
                'Activiteit'=>$project['buildingActivity'],'Functie'=>$project['buildingFunction'],'Projectadres'=>$project['address'],
                'Postcode'=>$project['zip'],'Plaats'=>$project['city'],'Land'=>$project['countryCode']])
            .'<h3>Aannemer (bron)</h3>'.self::fields(['Naam'=>$contractor['name'],'KvK'=>$contractor['cocNumber'],'Telefoon'=>$contractor['phone'],
                'Website'=>$contractor['website'],'Adres'=>$contractor['address'],'Postcode'=>$contractor['zip'],'Plaats'=>$contractor['city'],
                'Land'=>$contractor['countryCode']]).'</section>';
        $html.='<section class="mk-panel mk-intake" data-documents-state="available"><h2>Projectdocumenten ('.count($payload['documents']).')</h2>'
            .'<p class="mk-note">Documentlijst uit 12Build. Bestandsinhoud wordt niet permanent gekopieerd. '
            .($fileUrl!==null?'Openen haalt het bestand uitsluitend op ter inzage.':'Openen volgt na verificatie van de downloadroute.').'</p>'
            .self::documents($payload['documents'],$fileUrl).'</section>';
        $html.='<section class="mk-panel mk-intake" data-communication-state="available"><h2>Correspondentie ('.count($payload['communication']).')</h2>';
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
