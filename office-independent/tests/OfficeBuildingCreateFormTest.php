<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
use Brebo\Office\Buildings\OfficeBuildingCreateForm;
if (OfficeBuildingCreateForm::searchQuery(['street_address'=>' Loevesteinlaan 91 ','city'=>'Den Haag','postal_code'=>'']) !== 'Loevesteinlaan 91 Den Haag') throw new RuntimeException('Address query mismatch');
if (OfficeBuildingCreateForm::searchQuery(['postal_code'=>'1234 AB','street_address'=>'Teststraat 1']) !== 'Teststraat 1 1234 AB') throw new RuntimeException('Postal query mismatch');
putenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED=enabled');
$html=OfficeBuildingCreateForm::render(['street_address'=>'<test>']);
if (str_contains($html,'pdok_query') || !str_contains($html,'value="search_pdok"') || !str_contains($html,'&lt;test&gt;')) throw new RuntimeException('Form contract mismatch');
foreach (['office-building-create-fields','office-building-create-field','office-building-create-bag','value="create"','new_building[street_address]','new_building[postal_code]'] as $term) if (!str_contains($html,$term)) throw new RuntimeException('Missing form layout '.$term);
$css=file_get_contents(dirname(__DIR__).'/resources/office-buildings.css');
if (!str_contains($css,'office-building-create-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))')) throw new RuntimeException('Two-column layout missing');
echo "OfficeBuildingCreateFormTest OK\n";
