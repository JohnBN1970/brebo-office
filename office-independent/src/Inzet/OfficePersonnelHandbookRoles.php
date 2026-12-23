<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use Brebo\Office\Approval\OfficeTestRolePermissionPolicy;

require_once dirname(__DIR__)
    .'/Approval/OfficeTestRolePermissionPolicy.php';

final class OfficePersonnelHandbookRoles
{
    public static function available(): array
    {
        $roles = [];

        foreach (OfficeTestRolePermissionPolicy::roles() as $code=>$label) {
            if (preg_match('/\ARL-[0-9]{3}\z/D',$code)) {
                $roles[$code] = $label;
            }
        }

        return $roles;
    }

    public static function suggestedProjectCreate(string $code): ?bool
    {
        if (!array_key_exists($code,self::available())) {
            return null;
        }

        return OfficeTestRolePermissionPolicy::expectedProjectCreate($code);
    }
}
