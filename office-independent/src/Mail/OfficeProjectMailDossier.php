<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use PDO;
use DomainException;
use Brebo\Office\Project\OfficeNativeProjectAccess;

require_once __DIR__.'/OfficeMailContextAccess.php';
require_once __DIR__.'/OfficeMailContextLinksRepository.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';

/** Project communication reads the canonical mail links. Never copy mail or grant mailbox access. */
final class OfficeProjectMailDossier
{
    private OfficeMailContextAccess $mail;
    private OfficeNativeProjectAccess $projects;
    private OfficeMailContextLinksRepository $links;
    public function __construct(private readonly PDO $db)
    {
        $this->mail=new OfficeMailContextAccess($db);
        $this->projects=new OfficeNativeProjectAccess($db);
        $this->links=new OfficeMailContextLinksRepository($db);
    }
    public static function enabled(): bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            && getenv('OFFICE_NATIVE_PROJECTS_ENABLED')==='enabled'
            && getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_MAIL_BOARD_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_TEST_MAIL_CONTEXT_LINKS_ENABLED')==='enabled';
    }
    private function requireProject(string $actor,int $project,bool $write): void
    {
        if (!self::enabled() || !$this->mail->canAccessEntity('projects',$project,$actor)
            || ($write && !$this->projects->canManage((int)$actor,$project))) {
            throw new DomainException('project_mail_access_denied');
        }
    }

    /** Apply both ACLs before the result limit. Existing personal links remain owner-only. */
    public function linked(string $actor,int $project): array
    {
        $this->requireProject($actor,$project,false);
        $stmt=$this->db->prepare("SELECT m.id,m.subject,m.sender,m.received_at,b.label AS mailbox_label,b.mailbox_type
            FROM office_mail_context_links l JOIN office_mail_messages m ON m.id=l.message_id
            JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
            WHERE l.module_key='projects' AND l.entity_id=? AND b.active=1
            AND ((b.mailbox_type='functional' AND EXISTS (SELECT 1 FROM office_mail_mailbox_access a
                WHERE a.mailbox_id=b.id AND a.operator_id=? AND a.can_read=1))
                OR (b.mailbox_type='personal' AND b.owner_operator_id=?))
            ORDER BY m.received_at DESC,m.id DESC LIMIT 201");
        $stmt->execute([$project,$actor,$actor]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Search only accessible functional mail on explicit request. No personal suggestions. */
    public function candidates(string $actor,int $project,string $query): array
    {
        $this->requireProject($actor,$project,true);
        $query=trim($query);
        if (!preg_match('//u',$query) || mb_strlen($query)>120) throw new \InvalidArgumentException('invalid_mail_search');
        if (mb_strlen($query)<2) return [];
        $like='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';
        $stmt=$this->db->prepare("SELECT m.id,m.subject,m.sender,m.received_at,b.label AS mailbox_label,b.mailbox_type
            FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
            WHERE b.active=1 AND b.mailbox_type='functional'
            AND EXISTS (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id
                AND a.operator_id=? AND a.can_read=1)
            AND NOT EXISTS (SELECT 1 FROM office_mail_context_links l WHERE l.message_id=m.id
                AND l.module_key='projects' AND l.entity_id=?)
            AND (m.subject LIKE ? ESCAPE '!' OR m.sender LIKE ? ESCAPE '!')
            ORDER BY m.received_at DESC,m.id DESC LIMIT 51");
        $stmt->execute([$actor,$project,$like,$like]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function change(string $actor,int $project,int $message,string $action): void
    {
        $this->requireProject($actor,$project,true);
        if ($message<1 || !in_array($action,['link','unlink'],true)) throw new \InvalidArgumentException('invalid_mail_action');
        $canRead=function(int $id,string $operator) use ($action): bool {
            if (!$this->mail->canReadMessage($id,$operator)) return false;
            if ($action==='unlink') return true;
            $stmt=$this->db->prepare("SELECT 1 FROM office_mail_messages m JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
                WHERE m.id=? AND b.active=1 AND b.mailbox_type='functional'
                AND EXISTS (SELECT 1 FROM office_mail_mailbox_access a WHERE a.mailbox_id=b.id AND a.operator_id=? AND a.can_read=1)");
            $stmt->execute([$id,$operator]);
            return (bool)$stmt->fetchColumn();
        };
        $target=function(string $module,int $id,string $operator): bool {
            return $module==='projects' && $this->mail->canAccessEntity($module,$id,$operator)
                && $this->projects->canManage((int)$operator,$id);
        };
        if (!$canRead($message,$actor) || !$target('projects',$project,$actor)) throw new DomainException('mail_context_denied');
        // Keep idempotence, audit and atomic writes in the existing repository.
        if ($action==='link') $this->links->link($message,'projects',$project,$actor,$canRead,$target);
        else $this->links->unlink($message,'projects',$project,$actor,$canRead,$target);
    }

    public static function render(int $project,string $csrf,bool $manage,array $linked,array $candidates,string $query): string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $path='/office-test/projecten/detail';
        $base=$path.'?id='.$project.'&tab=dossier&category=email';
        $table=static function(array $rows,string $action,int $limit) use ($e,$base,$csrf,$manage): string {
            if ($rows===[]) return '<p>Geen toegankelijke berichten gevonden.</p>';
            $html='<div class="project-table-scroll"><table><thead><tr><th>Onderwerp</th><th>Afzender</th><th>Ontvangen</th><th>Mailbox</th>'.($manage?'<th>Actie</th>':'').'</tr></thead><tbody>';
            foreach(array_slice($rows,0,$limit) as $row) {
                $id=(int)$row['id'];
                $url='/office-test/email?inspect_mail='.$id.'#mailbord';
                $html.='<tr><td><a href="'.$e($url).'">'.$e(trim((string)$row['subject'])?:'(Geen onderwerp)').'</a></td><td>'.$e($row['sender']).'</td><td>'.$e($row['received_at']).'</td><td>'.$e($row['mailbox_label']).($row['mailbox_type']==='personal'?' · Privé (alleen eigenaar)':'').'</td>';
                if ($manage) {
                    $html.='<td><form method="post" class="project-mail-action" action="'.$e($base).'"><input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="message_id" value="'.$id.'"><input type="hidden" name="project_mail_action" value="'.$action.'"><button type="submit">'.($action==='link'?'Koppelen':'Ontkoppelen').'</button></form></td>';
                }
                $html.='</tr>';
            }
            $html.='</tbody></table></div>';
            if(count($rows)>$limit) $html.='<p class="project-muted">De eerste '.$limit.' toegankelijke berichten worden getoond.</p>';
            return $html;
        };
        $html='<section class="project-mail-register" aria-label="Projectmail"><h3>Projectmail</h3><p class="project-muted">Gekoppelde e-mails blijven in hun oorspronkelijke mailbox. Klik op een onderwerp voor het bericht en de bijlagen in E-mail. Een koppeling geeft geen extra leesrechten.</p>';
        $html.=$table($linked,'unlink',200);
        if($manage) {
            $html.='<details class="project-dossier-tools"'.($query!==''?' open':'').'><summary>+ Bestaande e-mail koppelen</summary>'
              .'<form class="office-dossier-form project-mail-search" method="get" action="'.$e($path).'">'
              .'<input type="hidden" name="id" value="'.$project.'"><input type="hidden" name="tab" value="dossier"><input type="hidden" name="category" value="email">'
              .'<label>Zoek onderwerp of afzender<input type="search" name="mail_q" value="'.$e($query).'" minlength="2" maxlength="120" required></label><button type="submit">Zoeken in werkmail</button></form>'
              .'<p class="project-muted">Alleen toegankelijke functionele mailboxen. Controleer het bericht en bevestig het juiste project; er wordt niets automatisch gekoppeld.</p>';
            if($query!=='') $html.=$table($candidates,'link',50);
            $html.='</details>';
        }
        return $html.'</section>';
    }
}
