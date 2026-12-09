<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
require_once __DIR__.'/OfficeFormalRevisionPolicy.php';
final class OfficeExternalRevisionGuard
{
    public static function validate(array $request,array $release,int $deal,int $currentRevision): int
    {
        if ($deal<1 || (int)($request['opportunity_id']??0)!==$deal || (int)($release['opportunity_id']??0)!==$deal) throw new \DomainException('Deal mismatch.');
        if (($request['status']??null)!=='approved' || (int)($request['approved_by']??0)<1 || empty($request['approved_at']) || trim((string)($request['evidence_reference']??''))==='') throw new \DomainException('Approved documented request required.');
        if ((int)($release['formal_revision']??-1)!==$currentRevision || (int)($release['id']??0)<1) throw new \DomainException('Release mismatch.');
        if (!hash_equals((string)($release['snapshot_sha256']??''),hash('sha256',(string)($release['snapshot_json']??'')))) throw new \DomainException('Snapshot integrity failure.');
        return OfficeFormalRevisionPolicy::nextRevision($currentRevision,true,'external',true,true,(int)($request['id']??0));
    }
}
