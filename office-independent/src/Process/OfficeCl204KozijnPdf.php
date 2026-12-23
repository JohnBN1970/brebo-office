<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once dirname(__DIR__)
    . '/Documents/OfficePdfWriter.php';

require_once __DIR__
    . '/OfficeCl204KozijnFields.php';

require_once __DIR__
    . '/OfficeCl204KozijnPhotoEvidence.php';

require_once __DIR__
    . '/OfficeCl204KozijnSketch.php';

use Brebo\Office\Documents\OfficePdfWriter;

final class OfficeCl204KozijnPdf
{
    private OfficePdfWriter $pdf;
    private float $y = 170;
    private string $subtitle = '';

    private function page(string $title): void
    {
        $this->pdf->finishPage();
        $this->pdf->heading($title, $this->subtitle);
        $this->y = 170;
    }

    private function space(float $height): void
    {
        if ($this->y + $height > 780) {
            $this->page('Kozijnopname - vervolg');
        }
    }

    private function section(string $title): void
    {
        $this->space(42);

        $this->pdf->rectangle(
            42, $this->y, 511, 24,
            [0.08,0.18,0.27]
        );

        $this->pdf->coloredText(
            51, $this->y+16,
            $title, 11, true, [1,1,1]
        );

        $this->y += 36;
    }

    private static function label(string $key): string
    {
        $labels = [
            'opnamedatum'=>'Opnamedatum',
            'opnemer'=>'Opgenomen door',
            'email'=>'E-mailadres',
            'referentie'=>'Project- / offertereferentie',
            'buiten_breedte_mm'=>'Buitenbreedte (mm)',
            'buiten_hoogte_mm'=>'Buitenhoogte (mm)',
            'binnen_breedte_mm'=>'Binnenbreedte (mm)',
            'binnen_hoogte_mm'=>'Binnenhoogte (mm)',
            'doorgang_breedte_mm'=>'Doorgang breedte (mm)',
            'doorgang_hoogte_mm'=>'Doorgang hoogte (mm)',
            'werkhoogte_mm'=>'Werkhoogte (mm)',
            'kleur_buiten'=>'Kleur buitenzijde',
            'kleur_binnen'=>'Kleur binnenzijde',
            'naam_ondertekenaar'=>'Naam ondertekenaar',
            'datum_ondertekening'=>'Datum ondertekening',
            'akkoord_opname'=>'Akkoord opnamegegevens'
        ];

        return $labels[$key]
            ?? ucfirst(str_replace('_',' ',$key));
    }

    private function field(
        string $label,
        mixed $value
    ): void {
        if (!is_scalar($value) && $value !== null) {
            throw new \InvalidArgumentException(
                'Invalid PDF field'
            );
        }

        $value = trim((string)$value);

        if ($value === '') {
            $value = 'Niet ingevuld';
        }

        $value = str_replace(
            ["\r\n","\r"], "\n", $value
        );

        $lines = [];

        foreach (explode("\n",$value) as $paragraph) {
            foreach (
                explode("\n",wordwrap(
                    $paragraph, 54, "\n", true
                )) as $line
            ) {
                $lines[] = $line;
            }
        }

        foreach ($lines as $index=>$line) {
            $this->space(19);

            $this->pdf->text(
                45, $this->y+11,
                $index===0 ? $label : '',
                9, true
            );

            $this->pdf->text(
                265, $this->y+11,
                $line, 9
            );

            $this->pdf->line(
                42,$this->y+17,
                553,$this->y+17
            );

            $this->y += 19;
        }
    }

    private function fields(
        array $values,
        array $keys
    ): void {
        foreach ($keys as $key) {
            $this->field(
                self::label($key),
                $values[$key] ?? null
            );
        }
    }

    private function drawing(
        string $title,
        mixed $raw,
        float $height = 230,
        bool $grid = true
    ): void {
        $this->space($height+45);

        $this->pdf->text(
            42,$this->y+12,$title,11,true
        );

        $this->y += 23;

        $x = 42;
        $top = $this->y;
        $w = 511;

        $this->pdf->rectangle(
            $x,$top,$w,$height,
            [0.98,0.98,0.98]
        );

        if ($grid) {
            for ($i=0;$i<=20;$i++) {
                $gx=$x+$w*$i/20;

                $this->pdf->line(
                    $gx,$top,$gx,$top+$height,
                    [0.88,0.90,0.92],0.4
                );
            }

            for ($i=0;$i<=10;$i++) {
                $gy=$top+$height*$i/10;

                $this->pdf->line(
                    $x,$gy,$x+$w,$gy,
                    [0.88,0.90,0.92],0.4
                );
            }
        }

        if ($raw === '' || $raw === null) {
            $raw = '[]';
        }

        $lines = is_string($raw)
            ? json_decode(
                $raw,true,512,JSON_THROW_ON_ERROR
            )
            : $raw;

        if ($lines === null) {
            $lines = [];
        }

        if (!is_array($lines)
            || count($lines)>1000) {
            throw new \InvalidArgumentException(
                'Invalid PDF drawing'
            );
        }

        foreach ($lines as $line) {
            foreach (['x1','y1','x2','y2'] as $key) {
                if (!isset($line[$key])
                    || !is_numeric($line[$key])
                    || !is_finite((float)$line[$key])
                    || $line[$key]<0
                    || $line[$key]>1) {
                    throw new \InvalidArgumentException(
                        'Invalid drawing coordinates'
                    );
                }
            }

            $this->pdf->line(
                $x+$w*$line['x1'],
                $top+$height*$line['y1'],
                $x+$w*$line['x2'],
                $top+$height*$line['y2'],
                [0.08,0.18,0.27],1.2
            );
        }

        if ($lines === []) {
            $this->pdf->text(
                $x+12,$top+20,
                'Niet ingevuld',9
            );
        }

        $this->y += $height+18;
    }

    /**
     * Photo resolver must return authorized image bytes.
     * Authorization failures abort the export.
     */
    public function render(
        int $opnameId,
        int $revision,
        array $data,
        ?callable $photoResolver = null
    ): string {
        if ($opnameId<1 || $revision<1) {
            throw new \InvalidArgumentException(
                'Invalid opname identity'
            );
        }

        $this->pdf = new OfficePdfWriter();

        $this->subtitle = sprintf(
            'Opname %d | Revisie %d',
            $opnameId,$revision
        );

        $form = $data['kozijnopname'] ?? [];
        $photos = $data['kozijn_fotobewijs'] ?? [];
        $schema = OfficeCl204KozijnFields::sections();

        if ($photos !== [] && $photoResolver === null) {
            throw new \DomainException(
                'Authorized photo resolver required'
            );
        }

        $this->page('BREBO Kozijnopname');

        $this->section('Algemene opnamegegevens');

        $this->fields(
            $form['algemeen'] ?? [],
            $schema['algemeen']
        );

        $this->section('Bereikbaarheid en logistiek');

        $this->fields(
            $form['logistiek'] ?? [],
            array_values(array_diff(
                $schema['logistiek'],
                ['situatieschets']
            ))
        );

        $this->page('Situatieschets');

        $this->section('Gebouw en bereikbaarheid');

        $this->drawing(
            'Situatieschets',
            $form['logistiek']['situatieschets'] ?? '',
            319.375
        );

        foreach ($form['kozijnen'] ?? [] as $row) {
            $position = (string)($row['positie'] ?? '');

            $this->page('Kozijnspecificatie');

            $this->section('Kozijn '.$position);

            $keys = array_values(array_diff(
                $schema['kozijn'],
                ['schets_binnen','schets_buiten']
            ));

            $this->fields($row,$keys);

            $this->page('Kozijnschetsen');

            $this->section('Kozijn '.$position);

            $this->drawing(
                'Binnenaanzicht',
                $row['schets_binnen'] ?? '[]'
            );

            $this->drawing(
                'Buitenaanzicht',
                $row['schets_buiten'] ?? '[]'
            );

            $categories =
                OfficeCl204KozijnPhotoEvidence::categories();

            $this->section('Fotobewijs');

            foreach ($categories as $category=>$label) {
                $matches = array_values(array_filter(
                    $photos,
                    static fn(array $photo): bool =>
                        ($photo['positie'] ?? null)
                            === $position
                        && ($photo['category'] ?? null)
                            === $category
                ));

                $this->field(
                    $label,
                    count($matches).' foto(s)'
                );

                foreach ($matches as $photo) {
                    $documentId =
                        (int)($photo['document_id'] ?? 0);

                    if ($documentId<1) {
                        throw new \DomainException(
                            'Invalid photo evidence'
                        );
                    }

                    $bytes = $photoResolver($documentId);

                    if (!is_string($bytes)
                        || $bytes==='') {
                        throw new \DomainException(
                            'Photo unavailable'
                        );
                    }

                    $this->page('Fotobewijs');

                    $this->section('Kozijn '.$position);

                    $this->field('Fotocategorie',$label);

                    $this->field(
                        'Documentnummer',
                        $documentId
                    );

                    $this->field(
                        'Registratierevisie',
                        $photo['registered_revision']
                            ?? null
                    );

                    $this->pdf->image(
                        $bytes,42,$this->y,511,490
                    );

                    $this->y += 505;
                }
            }
        }

        $this->page('Ondertekening opname');

        $signature = $form['ondertekening'] ?? [];

        $this->fields(
            $signature,
            [
                'naam_ondertekenaar',
                'datum_ondertekening',
                'akkoord_opname'
            ]
        );

        $this->drawing(
            'Handtekening',
            $signature['handtekening'] ?? '[]',
            160,false
        );

        $this->field(
            'Betekenis ondertekening',
            'Bevestiging opnamegegevens. Geen opdrachtverlening of offerteacceptatie.'
        );

        require_once __DIR__
            . '/OfficeCl204KozijnSignature.php';

        $proof = $data['kozijn_ondertekenbewijs'] ?? [];

        require_once __DIR__
            . '/OfficeCl204KozijnSignatureRevision.php';

        $signedBuildingId =
            (int)($proof['building_id'] ?? 0);

        if ($signedBuildingId>0
            && OfficeCl204KozijnSignatureRevision::verify(
                $data,
                $signedBuildingId,
                $opnameId,
                $revision
            )) {

            $this->field(
                'Ondertekende revisie',
                $proof['signed_revision']
            );

            $this->field(
                'Registrerende medewerker',
                $proof['actor_operator_id']
            );

            $this->field(
                'Gebouwregistratie',
                $proof['building_id']
            );

            $this->field(
                'Revisie SHA-256',
                $proof['revision_sha256']
            );
            $this->field(
                'Integriteitscontrole',
                'Opname-inhoud komt overeen met ondertekening'
            );

            $this->field(
                'Registratietijd UTC',
                $proof['registered_at_utc'] ?? ''
            );

            $this->field(
                'Inhoud SHA-256',
                $proof['content_sha256']
            );

            $this->field(
                'Ondertekening SHA-256',
                $proof['signature_sha256']
            );
        } else {
            $this->field(
                'Integriteitscontrole',
                'Geen geverifieerd ondertekenbewijs'
            );
        }

        return $this->pdf->render();
    }
}
