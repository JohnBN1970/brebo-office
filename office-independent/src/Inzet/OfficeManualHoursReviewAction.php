<?php
declare(strict_types=1);
namespace Brebo\Office\Inzet;

require_once __DIR__.'/OfficeManualHoursApprovalService.php';

final class OfficeManualHoursReviewAction
{
    /** Identity is supplied by the session provider, never by the posted body. */
    public static function apply(OfficeManualHoursApprovalService $service,string $reviewer,array $input): string
    {
        foreach (['registration_id','revision','decision','reason'] as $field) {
            if (!isset($input[$field]) || !is_string($input[$field])) throw new \InvalidArgumentException('Ongeldige beoordeling');
        }
        $id=filter_var($input['registration_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $revision=filter_var($input['revision'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!is_int($id) || !is_int($revision)) throw new \InvalidArgumentException('Ongeldige registratie of revisie');
        if ($input['decision']==='approve') {
            $service->approve($id,$reviewer,$revision,$input['reason']);
            return 'approved';
        }
        if ($input['decision']==='reject') {
            $service->reject($id,$reviewer,$revision,$input['reason']);
            return 'rejected';
        }
        throw new \InvalidArgumentException('Onbekende beslissing');
    }
}
