<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use Brebo\Office\Documents\OfficeAiProposalClient;
use Closure;
use DomainException;
use PDO;
use Throwable;

require_once __DIR__.'/OfficeMaintenanceRepository.php';
require_once __DIR__.'/OfficeMaintenancePhotos.php';
require_once dirname(__DIR__).'/Documents/OfficeAiProposalClient.php';

/** Read-only, explicitly requested photo analysis. No dossier mutation or automatic NEN score. */
final class OfficeMaintenanceAi
{
    public function __construct(private readonly PDO $db, private readonly ?Closure $provider = null) {}

    public static function available(): bool
    {
        return getenv('OFFICE_BASE_PATH') === '/office-test'
            && getenv('OFFICE_TEST_AI_PROPOSALS_ENABLED') === 'enabled'
            && getenv('OFFICE_TEST_AI_MAINTENANCE_PHOTO_ENABLED') === 'enabled'
            && extension_loaded('gd');
    }

    private function source(int $actor, int $buildingId, int $photoId, int $revision): array
    {
        if (!self::available()) throw new DomainException('AI-fotoanalyse is nog niet ingeschakeld.');
        (new OfficeMaintenanceAccess($this->db))->require($actor, $buildingId, true);
        $state = (new OfficeMaintenanceRepository($this->db))->load($actor, $buildingId);
        if ($state['revision'] !== $revision) throw new DomainException('Revisieconflict: vraag opnieuw een fotoanalyse aan.');
        return (new OfficeMaintenancePhotos($this->db))->inspectionPhoto($actor, $buildingId, $photoId);
    }

    /** Re-encode pixels only: no EXIF, filename, address, original file or embedded metadata sent. */
    private static function thumbnail(array $photo): string
    {
        $bytes = OfficeMaintenancePhotos::decode($photo);
        if ($bytes === null) throw new DomainException('Foto kan niet worden voorbereid.');
        $image = @imagecreatefromstring($bytes);
        if ($image === false) throw new DomainException('Foto kan niet worden voorbereid.');
        try {
            foreach ([768,512,384,256] as $limit) {
                $scale = min(1, $limit / max(imagesx($image), imagesy($image)));
                $width = max(1, (int)round(imagesx($image) * $scale));
                $height = max(1, (int)round(imagesy($image) * $scale));
                $canvas = imagecreatetruecolor($width, $height);
                if ($canvas === false) throw new DomainException('Foto kan niet worden voorbereid.');
                try {
                    if (!imagecopyresampled($canvas,$image,0,0,0,0,$width,$height,imagesx($image),imagesy($image))) throw new DomainException('Foto kan niet worden voorbereid.');
                    foreach ([80,60,40] as $quality) {
                        ob_start();
                        try { $ok = imagejpeg($canvas,null,$quality); $jpeg = ob_get_contents(); }
                        finally { ob_end_clean(); }
                        if ($ok && is_string($jpeg) && strlen($jpeg) > 4 && strlen($jpeg) <= 18000) return base64_encode($jpeg);
                    }
                } finally { imagedestroy($canvas); }
            }
        } finally { imagedestroy($image); }
        throw new DomainException('Foto te complex voor het beschikbare beeldbudget.');
    }

    public function suggest(int $actor, int $buildingId, int $photoId, int $revision, bool $confirmed): array
    {
        if (!$confirmed) throw new DomainException('Bevestig eerst dat deze foto voor AI-analyse mag worden verwerkt.');
        $photo = $this->source($actor,$buildingId,$photoId,$revision);
        $source = ['buildingId'=>(string)$buildingId,'photoId'=>(string)$photoId,'revision'=>$revision,'originalSha256'=>$photo['original_sha256']];
        $payload = ['kind'=>'maintenance_photo','actorId'=>(string)$actor] + $source + [
            'imageBase64'=>self::thumbnail($photo),
            'task'=>'Beschrijf zichtbare bouwdelen, mogelijke gebreken, onzekerheden en noodzakelijke vervolginspectie in het Nederlands.',
        ];
        try {
            $result = $this->provider !== null ? ($this->provider)($payload) : OfficeAiProposalClient::proposeMaintenancePhoto($payload);
        } catch (Throwable $e) {
            throw new DomainException('AI-fotoanalyse niet beschikbaar. Er is niets opgeslagen.',0,$e);
        }
        // Recheck the actor and original after the remote operation, before displaying the result.
        $current = $this->source($actor,$buildingId,$photoId,$revision);
        if (!hash_equals($photo['original_sha256'],$current['original_sha256'])) throw new DomainException('De bronfoto is gewijzigd; vraag opnieuw een analyse aan.');
        if (!is_array($result) || ($result['humanReviewRequired']??null)!==true || ($result['suggestedTools']??null)!==[]
            || !is_array($result['source']??null) || count($result['source'])!==count($source)) throw new DomainException('Ongeldig AI-voorstel.');
        foreach ($source as $key=>$value) if (($result['source'][$key]??null)!==$value) throw new DomainException('AI-voorstel verwijst niet naar de gekozen foto.');
        $observation=$result['maintenanceObservation']??null;
        if (!is_array($observation) || count($observation)!==4 || ($observation['human_review_required']??null)!==true
            || !self::validText($observation['summary']??null,1200)
            || !is_array($observation['observations']??null) || !array_is_list($observation['observations']) || count($observation['observations'])>8
            || !is_array($observation['limitations']??null) || !array_is_list($observation['limitations']) || count($observation['limitations'])>8) {
            throw new DomainException('Ongeldig AI-voorstel.');
        }
        foreach ($observation['observations'] as $row) {
            if (!is_array($row) || count($row)!==4 || !self::validText($row['building_part']??null,180) || !self::validText($row['visible_evidence']??null,500)) throw new DomainException('Ongeldige AI-waarneming.');
            foreach (['possible_defect','suggested_follow_up'] as $key)
                if (!array_key_exists($key,$row) || ($row[$key]!==null && !self::validText($row[$key],400,true))) throw new DomainException('Ongeldige AI-waarneming.');
        }
        foreach ($observation['limitations'] as $text) if (!self::validText($text,400)) throw new DomainException('Ongeldige AI-waarneming.');
        return ['source'=>$source,'observation'=>$observation];
    }

    private static function validText(mixed $value,int $max,bool $emptyAllowed=false): bool
    {
        return is_string($value) && preg_match('//u',$value)===1 && ($emptyAllowed || trim($value)!=='') && mb_strlen($value,'UTF-8')<=$max;
    }
}
