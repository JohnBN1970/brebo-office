<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class OfficeProjectmanagerReport
{
    private const GOTIK = ['geld'=>'Geld', 'organisatie'=>'Organisatie', 'tijd'=>'Tijd', 'informatie'=>'Informatie', 'kwaliteit'=>'Kwaliteit'];

    public static function validate(array $settings): void
    {
        self::recipients($settings);
        $first = $settings['first'] ?? '';
        if (!is_string($first) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $first)) throw new DomainException('Ongeldige verzenddatum.');
        $day = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $first.' 23:59', new DateTimeZone('Europe/Amsterdam'));
        if (!$day || $day->format('Y-m-d') !== $first || self::due($settings, $day) === null) {
            throw new DomainException('Ongeldige rapportagecyclus.');
        }
    }

    public static function recipients(array $settings): array
    {
        $raw = $settings['recipients'] ?? null;
        if (!is_string($raw) || strlen($raw) > 4000) throw new DomainException('Ongeldige ontvangers.');
        $addresses = array_values(array_unique(array_filter(array_map(
            static fn(string $address): string => strtolower(trim($address)), explode(',', $raw)
        ))));
        if ($addresses === [] || count($addresses) > 25) throw new DomainException('Vul één tot 25 ontvangers in.');
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) throw new DomainException('Ongeldig e-mailadres.');
        }
        return $addresses;
    }

    /** Return the scheduled period only on the dispatch day, after its configured local time. */
    public static function due(array $settings, DateTimeImmutable $now): ?array
    {
        $zone = new DateTimeZone('Europe/Amsterdam');
        $local = $now->setTimezone($zone);
        $every = $settings['every'] ?? 0;
        $first = $settings['first'] ?? '';
        $time = $settings['time'] ?? '';
        if (!is_int($every) || $every < 1 || $every > 366 || !is_string($first) || !is_string($time)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $first) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            return null;
        }
        $origin = DateTimeImmutable::createFromFormat('!Y-m-d', $first, $zone);
        if (!$origin || $origin->format('Y-m-d') !== $first) return null;
        $day = $local->setTime(0, 0);
        $elapsed = (int)$origin->diff($day)->format('%r%a');
        if ($elapsed < 0 || $elapsed % $every !== 0 || $local->format('H:i') < $time) return null;
        return [$day->modify('-'.($every - 1).' days')->format('Y-m-d'), $day->format('Y-m-d')];
    }

    public static function text(string $project, array $period, array $activities, array $documents, array $planning, ?array $finance = null): string
    {
        [$from, $to] = $period;
        $active = array_filter($activities, static fn(array $item): bool => empty($item['done']) && ($item['area'] ?? '') !== 'Toezicht');
        $rest = array_filter($documents, static fn(array $item): bool => in_array($item['kind'] ?? '', ['Restpunten','Snaglijst'], true) && ($item['status'] ?? '') !== 'Afgehandeld');
        $lines = [$project.' · Managementrapportage', 'Verslagperiode '.$from.' t/m '.$to, '',
            count($active).' open acties, '.count($rest).' open restpunten.', '', 'Planning en voortgang'];
        $latest = ($planning['versions'] ?? []);
        $version = $latest === [] ? null : $latest[array_key_last($latest)];
        foreach (($version['tasks'] ?? []) as $task) {
            $start = $task['plan']['start'] ?? '';
            $finish = $task['date'] ?? '';
            if ($start === '' || $finish === '' || $start > $to || $finish < $from) continue;
            $name = $task['values'][0] ?? '';
            $key = json_encode([mb_strtolower(trim($name)), mb_strtolower(trim($task['plan']['place'] ?? ''))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $progress = $planning['checks']['progress'.$key]['percent'] ?? null;
            $lines[] = $name.' · '.$start.' t/m '.$finish.($progress === null ? '' : ' · opgenomen '.$progress.'%');
        }
        foreach ($documents as $item) {
            if (($item['kind'] ?? '') !== 'Vergaderformulier' || ($item['date'] ?? '') < $from || ($item['date'] ?? '') > $to) continue;
            $lines[] = '';
            $lines[] = 'Vergadering · '.($item['title'] ?? '');
            foreach (self::GOTIK + ['decision'=>'Besluiten','actions'=>'Acties'] as $key => $label) {
                if (!empty($item[$key])) $lines[] = $label.' · '.$item[$key];
            }
        }
        $lines[] = '';
        $lines[] = 'Open acties en restpunten';
        foreach (($planning['milestones'] ?? []) as $milestone) {
            if (empty($milestone['done'])) $lines[] = 'Mijlpaal · '.($milestone['name'] ?? '').' · '.($milestone['date'] ?? '');
        }
        foreach ($active as $item) $lines[] = implode(' · ', array_filter([$item['values'][0] ?? '', $item['owner'] ?? '', $item['date'] ?? '']));
        foreach ($rest as $item) $lines[] = implode(' · ', array_filter([$item['place'] ?? '', $item['title'] ?? '', $item['due'] ?? '']));
        if ($finance !== null) {
            $lines[] = '';
            $lines[] = 'Financiële stand aannemer';
            foreach (['budget'=>'Projectbudget','deposit'=>'Vastgelegd bouwdepot'] as $key => $label) {
                if (isset($finance['depot'][$key])) $lines[] = $label.' € '.number_format(self::cents($finance['depot'][$key]) / 100, 2, ',', '.');
            }
            $advised = 0;
            $paid = 0;
            foreach ($finance['terms'] as $term) {
                if (in_array($term['state'] ?? '', ['Geadviseerd','Akkoord opdrachtgever'], true)) $advised += self::cents($term['advice']);
                if (($term['state'] ?? '') === 'Extern betaald') $paid += self::cents($term['paid']);
            }
            $lines[] = '';
            $lines[] = 'Open betaaladviezen € '.number_format($advised / 100, 2, ',', '.');
            $lines[] = 'Extern bevestigd betaald € '.number_format($paid / 100, 2, ',', '.');
        }
        return implode("\n", $lines);
    }

    private static function cents(string $value): int
    {
        [$whole, $fraction] = explode('.', $value);
        return (int)$whole * 100 + (int)$fraction;
    }
}
