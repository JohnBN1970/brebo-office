<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportTemplates;
use Brebo\Office\Documents\OfficeReportFactory;

require_once __DIR__.'/../src/Documents/OfficeReportTemplates.php';
require_once __DIR__.'/../src/Documents/OfficeReportFactory.php';

foreach (OfficeReportTemplates::all() as $type=>$template) {
    $draft=OfficeReportFactory::create('Test rapportage',$type);

    if ($draft['title']!=='Test rapportage'
        || $draft['report_type']!==$type
        || $draft['status']!=='draft'
        || array_column($draft['chapters'],'title')
            !==$template['chapters']) {
        throw new RuntimeException($type.' FAIL');
    }

    echo strtoupper($type)." PASS\n";
}

foreach ([
    ['', 'expertise'],
    ['Test', 'unknown'],
    [str_repeat('a',201),'free']
] as [$title,$type]) {
    $denied=false;

    try {
        OfficeReportFactory::create($title,$type);
    } catch (InvalidArgumentException $error) {
        $denied=true;
    }

    if (!$denied) {
        throw new RuntimeException('VALIDATION FAIL');
    }

    echo "INVALID_INPUT_BLOCKED PASS\n";
}

echo "REPORT_FACTORY=PASS\n";
