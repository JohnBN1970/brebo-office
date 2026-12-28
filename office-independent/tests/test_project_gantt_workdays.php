<?php
declare(strict_types=1);

require_once dirname(__DIR__)
    . '/src/Project/OfficeProjectPlanReader.php';

use Brebo\Office\Project\OfficeProjectPlanReader as Reader;

function checkWorkdays(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: '.$label);
    }
    echo "PASS: $label\n";
}

function dateValue(string $date): DateTimeImmutable
{
    return new DateTimeImmutable(
        $date,
        new DateTimeZone('Europe/Brussels')
    );
}

function days(string $from, string $to): float
{
    return Reader::workingDaysBetween(
        dateValue($from),
        dateValue($to)
    );
}

putenv('OFFICE_TEST_INZET_CLOSED_HOLIDAYS=');

checkWorkdays(
    Reader::delayColor(-1.0) === 'darkgreen',
    'Voor op schema'
);

checkWorkdays(
    Reader::delayColor(0.0) === 'green',
    'Op schema'
);

checkWorkdays(
    Reader::delayColor(0.001) === 'red',
    'Positieve vertraging'
);

checkWorkdays(
    days('2026-12-04','2026-12-17') === 9.0,
    'Negen werkdagen'
);

checkWorkdays(
    Reader::delayColor(
        days('2026-12-04','2026-12-17')
    ) === 'red',
    'Negen werkdagen rood'
);

checkWorkdays(
    days('2026-12-04','2026-12-18') === 10.0,
    'Tien werkdagen'
);

checkWorkdays(
    Reader::delayColor(
        days('2026-12-04','2026-12-18')
    ) === 'purple',
    'Tien werkdagen paars'
);

checkWorkdays(
    days('2026-12-18','2026-12-20') === 0.0,
    'Weekend uitgesloten'
);

checkWorkdays(
    days('2026-12-24','2026-12-25') === 1.0,
    'Niet ingestelde feestdag telt mee'
);

putenv(
    'OFFICE_TEST_INZET_CLOSED_HOLIDAYS='
    .'christmas_1,christmas_2,new_year'
);

checkWorkdays(
    days('2026-12-24','2026-12-28') === 1.0,
    'Kerstsluiting uitgesloten'
);

checkWorkdays(
    days('2026-12-24','2027-01-08') === 9.0,
    'Jaarwisseling negen werkdagen'
);

checkWorkdays(
    Reader::delayColor(
        days('2026-12-24','2027-01-08')
    ) === 'red',
    'Jaarwisseling rood'
);

checkWorkdays(
    days('2026-12-24','2027-01-11') === 10.0,
    'Jaarwisseling tien werkdagen'
);

checkWorkdays(
    Reader::delayColor(
        days('2026-12-24','2027-01-11')
    ) === 'purple',
    'Jaarwisseling paars'
);

checkWorkdays(
    Reader::workingDuration(
        dateValue('2026-12-24'),
        dateValue('2026-12-29')
    ) === 2.0,
    'Gewogen duur zonder kerst en weekend'
);

echo "WORKDAY_REGRESSION=PASS\n";
