<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use PDO;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Documents\OfficeProjectDocumentService;

require_once __DIR__.'/OfficeNativeProjectAccess.php';
foreach (['OfficePrivateFileStorage','OfficeDocumentRegistry','OfficeProjectDocumentService'] as $file) {
    require_once dirname(__DIR__).'/Documents/'.$file.'.php';
}

/** A project dossier is a projection of the existing private document registry.
 * The fixed intake source identifies the entry type, not a second file or ledger.
 * Multi-context records are excluded unless the owning module authorizes them.
 */
final class OfficeProjectDossier
{
    public const CATEGORIES = [
        'vergadering'=>'Vergaderingen', 'werkplan'=>'Werkplannen', 'informatie'=>'Informatie',
        'communicatie'=>'Communicatie', 'email'=>'E-mails', 'foto'=>'Foto’s',
        'spraak'=>'Spraakopnamen', 'document'=>'Documenten', 'notitie'=>'Notities',
        'extra-werk'=>'Extra werk (signalering)', 'vgm-plan'=>'VGM-plan',
        'toolbox'=>'Toolbox', 'werkplekinspectie'=>'Werkplekinspectie', 'incident'=>'Incident / VGM-melding',
    ];
    private const PREFIX = 'office_project_dossier_';
    private const AUDIO = ['audio/mpeg','audio/mp4','audio/x-m4a','audio/wav','audio/x-wav','audio/ogg','audio/webm','audio/aac','audio/x-hx-aac-adts','audio/flac'];
    private const IMAGE = ['image/jpeg','image/png'];
    private const OTHER = [
        'application/pdf','text/plain','message/rfc822',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    private OfficeNativeProjectAccess $access;
    private OfficeDocumentRegistry $registry;
    public function __construct(private readonly PDO $db, private readonly OfficePrivateFileStorage $storage)
    {
        $this->access = new OfficeNativeProjectAccess($db);
        $this->registry = new OfficeDocumentRegistry($db);
    }
    public static function forTab(string $tab): array
    {
        return match ($tab) {
            'vgm'=>array_intersect_key(self::CATEGORIES, array_flip(['vgm-plan','toolbox','werkplekinspectie','incident'])),
            'extra-werk'=>['extra-werk'=>self::CATEGORIES['extra-werk']],
            'dossier'=>self::CATEGORIES,
            default=>[],
        };
    }
    public static function accepts(string $category, string $mime): bool
    {
        if (!isset(self::CATEGORIES[$category])) return false;
        if ($category==='spraak') return in_array($mime,self::AUDIO,true);
        if ($category==='foto') return in_array($mime,self::IMAGE,true);
        return in_array($mime,array_merge(self::OTHER,self::IMAGE),true);
    }
    private function authorize(int $actor,int $project,bool $write): void
    {
        if (!($write?$this->access->canManage($actor,$project):$this->access->canRead($actor,$project))) {
            throw new \DomainException('project_dossier_access_denied');
        }
    }
    public function list(int $actor,int $project,string $tab,string $category='',string $search=''): array
    {
        $this->authorize($actor,$project,false);
        $allowed=self::forTab($tab);
        if ($allowed===[] || ($category!=='' && !isset($allowed[$category])) || strlen($search)>240) {
            throw new \InvalidArgumentException('invalid_dossier_filter');
        }
        // Values in this SQL expression are fixed application constants, not input.
        $cases=[];
        foreach (array_keys(self::CATEGORIES) as $type) {
            $cases[]="WHEN '".self::PREFIX.$type."' THEN '".$type."'";
        }
        $sql="SELECT * FROM (
          SELECT d.id,d.title,d.original_filename,d.mime_type,d.created_at,
           COALESCE((SELECT CASE MIN(s.source_system) ".implode(' ',$cases)." ELSE NULL END
             FROM office_document_sources s WHERE s.document_id=d.id AND s.source_system IN (".
             implode(',',array_map(static fn(string $type):string=>"'".self::PREFIX.$type."'",array_keys(self::CATEGORIES))).")),
             CASE WHEN d.mime_type IN ('image/jpeg','image/png') THEN 'foto'
                  WHEN d.mime_type LIKE 'audio/%' THEN 'spraak'
                  WHEN d.mime_type='message/rfc822' THEN 'email' ELSE 'document' END) AS category
          FROM office_documents d JOIN office_document_originals o ON o.id=d.original_id
          WHERE d.lifecycle_status='active' AND o.storage_provider='office_private'
          AND EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND c.context_type='project' AND c.context_id=?)
          AND NOT EXISTS (SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id AND NOT (c.context_type='project' AND c.context_id=?))
        ) dossier WHERE category IN (".implode(',',array_fill(0,count($allowed),'?')).")";
        $params=[(string)$project,(string)$project,...array_keys($allowed)];
        if ($category!=='') { $sql.=' AND category=?'; $params[]=$category; }
        if ($search!=='') {
            $like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';
            $sql.=" AND (title LIKE ? ESCAPE '!' OR original_filename LIKE ? ESCAPE '!')";
            array_push($params,$like,$like);
        }
        $stmt=$this->db->prepare($sql.' ORDER BY created_at DESC,id DESC LIMIT 201');
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** File intake is attachment-only; never execute or render untrusted contents. */
    public function upload(int $actor,int $project,string $category,string $title,array $file): int
    {
        $this->authorize($actor,$project,true);
        if (($file['error']??null)!==UPLOAD_ERR_OK || !is_string($file['tmp_name']??null)
            || !is_string($file['name']??null) || !is_uploaded_file($file['tmp_name'])) {
            throw new \InvalidArgumentException('invalid_upload');
        }
        $size=filesize($file['tmp_name']);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($size===false || $size<1 || $size>25*1024*1024 || !is_string($mime) || !self::accepts($category,$mime)) {
            throw new \InvalidArgumentException('unsupported_dossier_file');
        }
        $name=trim(basename(str_replace('\\','/',$file['name'])));
        return $this->record($actor,$project,$category,$title,$name,$mime,$file['tmp_name']);
    }
    public function note(int $actor,int $project,string $category,string $title,string $text): int
    {
        $this->authorize($actor,$project,true);
        $text=trim($text);
        if (!self::accepts($category,'text/plain') || $text==='' || strlen($text)>60000 || !preg_match('//u',$text)) {
            throw new \InvalidArgumentException('invalid_dossier_note');
        }
        $tmp=tempnam(sys_get_temp_dir(),'office-dossier-');
        if ($tmp===false) throw new \RuntimeException('temporary_file_failed');
        try {
            chmod($tmp,0600);
            if (file_put_contents($tmp,$text)!==strlen($text)) throw new \RuntimeException('note_write_failed');
            return $this->record($actor,$project,$category,$title,'notitie.txt','text/plain',$tmp);
        } finally { @unlink($tmp); }
    }
    private function record(int $actor,int $project,string $category,string $title,string $name,string $mime,string $path): int
    {
        $title=trim($title);
        if ($title==='' || strlen($title)>255 || $name==='' || strlen($name)>255
            || preg_match('/[\x00-\x1f\x7f]/',$name) || !self::accepts($category,$mime)) {
            throw new \InvalidArgumentException('invalid_dossier_metadata');
        }
        $stored=$this->storage->put($path);
        // Keep document, provenance and project context atomic. Originals are immutable
        // and may already exist; an unreferenced blob after rollback is not exposed.
        $this->db->beginTransaction();
        try {
            $this->authorize($actor,$project,true);
            $id=$this->registry->register($stored,$title,$name,$mime,self::PREFIX.$category,
                'operator:'.$actor.':'.bin2hex(random_bytes(16)));
            $this->registry->attachContext($id,'project',(string)$project,'origin');
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
    public function download(int $actor,int $project,int $id): array
    {
        $this->authorize($actor,$project,false);
        return (new OfficeProjectDocumentService($this->db,$this->storage,$this->registry,$this->access))
            ->authorizedDownload($actor,$project,$id);
    }

    /** Document cards filter the register; the optional OnSite card opens its owning inbox.
     * The caller must enforce the same project rights, environment and release gates as that inbox.
     */
    public static function categoryNavigation(int $project,string $tab,string $selected='',string $search='',bool $onsiteReportsAvailable=false): string
    {
        $allowed=self::forTab($tab);
        if (!in_array($tab,['dossier','vgm'],true)) return '';
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $keys=$tab==='dossier'?['vergadering','werkplan','informatie','communicatie','email','foto','spraak','document','notitie']:array_keys($allowed);
        if ($selected!=='' && isset($allowed[$selected]) && !in_array($selected,$keys,true)) $keys[]=$selected;
        $labels=[''=>'Alles'];
        foreach ($keys as $key) $labels[$key]=$allowed[$key];
        $icons=[''=>'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
            'vergadering'=>'M3 3h18v14H9l-6 4z M7 8h10 M7 12h8',
            'werkplan'=>'M7 3h10v4H7z M5 5H3v16h18V5h-2 M7 12h10 M7 16h10',
            'informatie'=>'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20 M12 11v6 M12 7h.01',
            'communicatie'=>'M3 4h18v13H9l-6 4z M7 9h10 M7 13h7',
            'email'=>'M3 5h18v14H3z M3 6l9 7 9-7',
            'foto'=>'M3 5h18v14H3z M8 10h.01 M3 17l6-6 5 5 3-3 4 4',
            'spraak'=>'M9 4a3 3 0 0 1 6 0v8a3 3 0 0 1-6 0z M5 10v2a7 7 0 0 0 14 0v-2 M12 19v3 M9 22h6',
            'document'=>'M3 6V3h8l3 3h7v15H3z',
            'notitie'=>'M4 3h16v13l-5 5H4z M15 21v-5h5 M7 8h10 M7 12h10',
            'vgm-plan'=>'M12 2 3 6v6c0 5 5 9 9 10 4-1 9-5 9-10V6z M8 12l3 3 5-6',
            'toolbox'=>'M3 7h18v14H3z M8 7V3h8v4 M3 12h18 M10 10h4v4h-4z',
            'werkplekinspectie'=>'M7 3h10v4H7z M5 5H3v16h18V5h-2 M7 12l2 2 5-5 M7 18h10',
            'incident'=>'M12 3 2 21h20z M12 9v5 M12 17h.01',
            'extra-werk'=>'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20 M12 7v10 M7 12h10'];
        $base='/office-test/projecten/detail?id='.$project.'&tab='.$tab;
        $html='<nav class="project-category-grid" aria-label="Dossiercategorieën">';
        foreach ($labels as $key=>$label) {
            $url=$base.($key!==''?'&category='.rawurlencode($key):'').($search!==''?'&q='.rawurlencode($search):'');
            $html.='<a class="project-category-card"'.($key===$selected?' aria-current="page"':'').' href="'.$e($url).'">'
              .'<svg aria-hidden="true" focusable="false" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'.$icons[$key].'"/></svg><span>'.$e($label).'</span></a>';
        }
        if ($tab==='dossier' && $onsiteReportsAvailable && $project>0) {
            $url='/office-test/projecten/onsite-meldingen?id='.$project;
            $html.='<a class="project-category-card" href="'.$e($url).'">'
              .'<svg aria-hidden="true" focusable="false" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 4h18v13H9l-6 4z M7 9h10 M7 13h7"/></svg><span>OnSite-meldingen</span></a>';
        }
        return $html.'</nav>';
    }

    /** Explain the separate sources without exposing any report content or granting access. */
    public static function speechNotice(int $project,string $selected,bool $onsiteReportsAvailable,bool $canManageTest): string
    {
        if ($selected!=='spraak') return '';
        $html='<p class="project-muted">Hier staan de opgeslagen audiobestanden. OnSite verstuurt de gecontroleerde tekst van een spraakmelding, niet de tijdelijke opname.';
        if ($onsiteReportsAvailable && $project>0) {
            $html.=' <a href="/office-test/projecten/onsite-meldingen?id='.$project.'">Bekijk ontvangen OnSite-meldingen</a>.';
        } elseif ($canManageTest) {
            $html.=' De OnSite-meldingenservice is nog niet vrijgegeven of beschikbaar.';
        }
        return $html.'</p>';
    }

    public static function render(int $project,string $tab,string $csrf,bool $write,array $rows,string $category='',string $search=''): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $allowed=self::forTab($tab);
        if ($allowed===[] || ($category!=='' && !isset($allowed[$category]))) throw new \InvalidArgumentException('invalid_dossier_tab');
        $path='/office-test/projecten/detail';
        $base=$path.'?id='.$project.'&tab='.$tab;
        $options=static function(string $selected,bool $all)use($allowed,$e):string {
            $html=$all?'<option value="">Alle categorieën</option>':'';
            foreach($allowed as $key=>$label) $html.='<option value="'.$e($key).'"'.($selected===$key?' selected':'').'>'.$e($label).'</option>';
            return $html;
        };
        $html='<div class="project-dossier-register">';
        if ($write) {
            $html.='<details class="project-dossier-tools"><summary>+ Vastleggen</summary>'
              .'<form class="office-dossier-form" method="post" enctype="multipart/form-data" action="'.$e($base).'">'
              .'<input type="hidden" name="dossier_action" value="save"><input type="hidden" name="csrf" value="'.$e($csrf).'">'
              .'<label>Categorie<select name="category" required>'.$options($category!==''?$category:array_key_first($allowed),false).'</select></label>'
              .'<label>Onderwerp<input name="title" maxlength="255" required></label>'
              .'<label>Notitie / verslag<textarea name="note" rows="6" maxlength="30000"></textarea></label>'
              .'<label>Of bestand (max. 25 MB)<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.txt,.eml,.docx,.xlsx,.pptx,.mp3,.m4a,.wav,.ogg,.webm,.aac,.flac"></label>'
              .'<p class="project-muted">Kies tekst óf één bestand. Foto’s en spraakopnamen moeten als bestand worden toegevoegd. Neem alleen projectinformatie op die voor de projectleden bestemd is. Medische gegevens en personeelsdossiers horen hier niet thuis.</p>'
              .'<button type="submit">Vastleggen</button></form></details>';
        }
        $html.='<form class="office-dossier-form project-dossier-filter" method="get" action="'.$e($path).'">'
          .'<input type="hidden" name="id" value="'.$project.'"><input type="hidden" name="tab" value="'.$e($tab).'">'
          .'<label>Categorie<select name="category">'.$options($category,true).'</select></label>'
          .'<label>Zoeken<input name="q" type="search" maxlength="120" value="'.$e($search).'" placeholder="Onderwerp of bestandsnaam"></label>'
          .'<button type="submit">Zoeken</button></form>';
        $entries='';
        foreach(array_slice($rows,0,200) as $row) {
            if (!isset($allowed[$row['category']])) continue;
            $url=$base.'&dossier_document='.(int)$row['id'];
            $entries.='<article class="project-dossier-entry"><div class="project-dossier-entry-meta"><small>'.$e($row['created_at']).'</small>'
              .'<span class="project-workspace-status">'.$e($allowed[$row['category']]).'</span></div><div class="project-dossier-entry-content"><h3>'.$e($row['title']).'</h3>'
              .'<div class="project-dossier-entry-actions"><a href="'.$e($url).'">'.$e($row['original_filename']).'</a>'
              .($row['mime_type']==='text/plain'?' <a class="project-workspace-action" href="'.$e($url.'&read=1').'">Lezen</a>':'').'</div></div></article>';
        }
        if ($entries==='') $html.='<p class="project-workspace-empty" role="status">Geen toegankelijke registraties gevonden.</p>';
        else {
            $html.='<div class="project-dossier-timeline" aria-label="Registraties op datum">'.$entries.'</div>';
            if(count($rows)>200) $html.='<p>De eerste 200 resultaten. Gebruik categorie en zoekterm om verder te zoeken.</p>';
        }
        return $html.'<p class="project-muted">Documenten met extra beveiligde contexten blijven in hun eigen module. De tijdlijn toont de registratiedatum, niet de datum van een gebeurtenis.</p></div>';
    }
}
