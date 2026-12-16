<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Finance/OfficeFinancialDisplaySettings.php';
use Brebo\Office\Finance\OfficeFinancialDisplaySettings;
foreach ([['EUR','nl-NL'],['USD','en-GB'],['GBP','nl-NL']] as [$currency,$locale]) {
    OfficeFinancialDisplaySettings::validate($currency,$locale);
}
foreach ([['JPY','nl-NL'],['EUR','fr-FR'],['','nl-NL']] as [$currency,$locale]) {
    try { OfficeFinancialDisplaySettings::validate($currency,$locale); throw new RuntimeException('Expected validation rejection'); }
    catch (DomainException $expected) {}
}
echo "OFFICE_FINANCIAL_SETTINGS_OK\n";

$page=file_get_contents(dirname(__DIR__).'/public/office-financial-settings.php');
$forms=file_get_contents(dirname(__DIR__).'/resources/office-forms.css');
if (preg_match('/<style\b|\sstyle\s*=/i',$page) || !str_contains($page,"style-src 'self';")
    || !str_contains($page,'/office-test/assets/office-forms.css')
    || !str_contains($page,'class="office-form-grid"') || !str_contains($forms,'.office-form-grid')) {
    throw new RuntimeException('Financial settings must use shared external form styling');
}
foreach (['OfficeTestSiteAdministratorAccess','hash_equals($csrf,$_POST[\'csrf\'])','name="currency"','name="locale"'] as $required) {
    if (!str_contains($page,$required)) throw new RuntimeException('Financial settings guard or input contract changed: '.$required);
}
echo "FINANCIAL_SETTINGS_EXTERNAL_CSS=PASS\n";
