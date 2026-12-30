<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;

use PDO;
use RuntimeException;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;
use Brebo\Office\Documents\OfficePrivateFileStorage;

final class OfficeCrmPrintIdentity
{
    private function __construct(private string $dir, private PDO $db) {}

    public static function open(PDO $db): ?self
    {
        if (getenv('OFFICE_BASE_PATH') !== '/office-test') return null;
        $root = (string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT');
        if ($root === '') return null;
        require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
        try {
            new OfficePrivateFileStorage($root);
            $dir = realpath($root).'/office-test-crm-logos';
            if (is_link($dir)) return null;
            return new self($dir, $db);
        } catch (\Throwable) {
            return null;
        }
    }

    public function admin(int $actor): bool
    {
        require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';
        return (new OfficeTestSiteAdministratorAccess($this->db))->isAuthorized((string)$actor, true);
    }

    private function read(string $key): string
    {
        $path = $this->dir.'/'.$key;
        if (is_link($path) || !is_file($path)) return '';
        return (string)@file_get_contents($path, false, null, 0, 75001);
    }

    public function issuerId(): int
    {
        return (int)$this->read('issuer');
    }

    private static function mime(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes)>75000) return '';
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info[0]<1 || $info[1]<1 || $info[0]>2400 || $info[1]>1200) return '';
        return match ($info[2]) {
            IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', default => ''
        };
    }

    public function logo(int $id): string
    {
        if ($id<1) return '';
        $bytes = $this->read('relation-'.$id);
        $mime = self::mime($bytes);
        return $mime === '' ? '' : 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    public function issuer(): array
    {
        $id = $this->issuerId();
        if ($id<1) return [];
        $q = $this->db->prepare("SELECT display_name,street,postal_code,city FROM office_crm_relations
            WHERE id=? AND relation_kind='company' AND status='active'");
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) return [];
        return ['name'=>$r['display_name'],'street'=>$r['street']??'','zip'=>$r['postal_code']??'',
            'city'=>$r['city']??'','logo'=>$this->logo($id)];
    }

    /** Called only by the authenticated CRM editor after its write and CSRF checks. */
    public function change(int $actor, int $id, string $action, array $file): void
    {
        if ($id<1 || !$this->admin($actor)) throw new RuntimeException('Beheerrecht vereist.');
        $q = $this->db->prepare("SELECT 1 FROM office_crm_relations WHERE id=? AND relation_kind='company' AND status='active'");
        $q->execute([$id]);
        if (!$q->fetchColumn()) throw new RuntimeException('Kies een actieve organisatie.');
        $key = 'relation-'.$id;
        if ($action==='issuer') {
            $key = 'issuer';
            $bytes = (string)$id;
        } elseif ($action==='clear_logo') {
            $bytes = '';
        } elseif ($action==='logo') {
            $tmp = $file['tmp_name']??'';
            if (($file['error']??null)!==UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp))
                throw new RuntimeException('Kies een logobestand.');
            $bytes = (string)file_get_contents($tmp, false, null, 0, 75001);
            if (self::mime($bytes)==='') throw new RuntimeException('Kies PNG of JPG tot 75 kB en 2400 × 1200 pixels.');
        } else {
            throw new RuntimeException('Onbekende actie.');
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir,0700) && !is_dir($this->dir))
            throw new RuntimeException('Privéopslag ontbreekt.');
        $tmp = tempnam($this->dir, 'crm-');
        if (!$tmp) throw new RuntimeException('Opslag mislukt.');
        try {
            if (dirname($tmp)!==$this->dir || !chmod($tmp,0600) || file_put_contents($tmp,$bytes)!==strlen($bytes)
                || !rename($tmp,$this->dir.'/'.$key)) throw new RuntimeException('Opslag mislukt.');
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }
}
