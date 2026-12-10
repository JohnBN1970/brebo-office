<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Process/OfficeFr201FormView.php';
use Brebo\Office\Process\OfficeFr201FormView as View;
if (View::render(1,[],0,'','csrf',true) !== '') throw new RuntimeException('Action required');
if (View::render(1,[],0,'/office-test/crm/aanvragen/detail','',true) !== '') throw new RuntimeException('CSRF required');
$readOnly=View::render(1,[],0,'/office-test/crm/aanvragen/detail','csrf',false);
if (str_contains($readOnly,'<form')) throw new RuntimeException('Read-only form editable');
$html=View::render(12,['contract_party'=>'<script>alert(1)</script>'],2,'/office-test/crm/aanvragen/detail','csrf',true);
if (str_contains($html,'<script>') || !str_contains($html,'&lt;script&gt;')) throw new RuntimeException('XSS escape failed');
foreach (['expected_revision','csrf_token','change_reason','fr201_action'] as $name) {
    if (!str_contains($html,'name="'.$name.'"')) throw new RuntimeException('Missing '.$name);
}
foreach (['contact_email','relation_id','owner_user_id','received_at'] as $master) {
    if (str_contains($html,'name="fr201['.$master.']"')) {
        throw new RuntimeException('CRM master data must not be editable: '.$master);
    }
}
foreach (['Opdracht en gewenste uitkomst','Gebouw, materialen en bewijsstukken','Planning, budget en ontbrekende informatie','Contact en registratie'] as $section) {
    if (!str_contains($html, '<legend>'.$section.'</legend>')) throw new RuntimeException('Missing intake section: '.$section);
}
foreach (['desired_result','scope','location','materials','quantities','documents','planning','uncertainties'] as $field) {
    if (substr_count($html, 'name="fr201['.$field.']"') !== 1) throw new RuntimeException('Missing or duplicate intake field: '.$field);
}
echo "FR-201 form view OK\n";
