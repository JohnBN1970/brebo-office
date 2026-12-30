<?php
declare(strict_types=1);

namespace Brebo\Office\Calculation;

use PDO;
use DomainException;

require_once __DIR__.'/OfficeCalcWorksheet.php';
require_once dirname(__DIR__).'/Crm/OfficeCrmPrintIdentity.php';

final class OfficeCalcWorksheetHttp
{
    /** Called after session, draft and CRM scope checks and, for writes, the existing CSRF guard. */
    public static function api(PDO $db, int $draft, int $actor, callable $rights, string $mode): never
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        header('Content-Type: application/json; charset=utf-8');
        try {
            $sheets = new OfficeCalcWorksheet($db);
            if ($_SERVER['REQUEST_METHOD']==='GET') {
                $result = match ($mode) {
                    'list' => ['records'=>$sheets->index($draft, $actor, $rights)],
                    'open' => $sheets->open($draft, $actor, $rights, (int)filter_var($_GET['revision']??null,FILTER_VALIDATE_INT)),
                    default => throw new DomainException('Onbekende actie.'),
                };
            } elseif ($_SERVER['REQUEST_METHOD']==='POST' && $mode==='save' && ($_POST['action']??null)==='save_bouwcalc'
                && is_string($_POST['worksheet']??null) && is_string($_POST['expected_revision']??null)) {
                $result = $sheets->save($draft, $actor, $rights, $_POST['expected_revision'], $_POST['worksheet']);
            } else {
                throw new DomainException('Ongeldige werkbladactie.');
            }
            echo json_encode($result, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        } catch (OfficeCalcDraftConflict) {
            http_response_code(409);
            echo '{"error":"Deze revisie is verouderd."}';
        } catch (DomainException|\JsonException|\TypeError $e) {
            http_response_code(422);
            echo '{"error":"Controleer werkblad, deal en revisie."}';
        } catch (\Throwable) {
            http_response_code(503);
            echo '{"error":"Werkblad tijdelijk niet beschikbaar."}';
        }
        exit;
    }

    public static function asset(string $asset): never
    {
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
        header('Content-Type: application/javascript; charset=utf-8');
        if ($asset==='reader') {
            readfile(__DIR__.'/BouwCalc/reader.min.js');
        } elseif ($asset==='app') {
            readfile(__DIR__.'/BouwCalc/pdf-lib.min.js');
            echo "\n;\n";
            readfile(__DIR__.'/BouwCalc/uitdraai.js');
            echo "\n;\n";
            readfile(__DIR__.'/BouwCalc/app.js');
        } else {
            http_response_code(404);
        }
        exit;
    }

    public static function render(PDO $db, int $draft, int $deal, int $actor, callable $rights, string $number,
        string $token, string $csrf, string $nonce, array $rates, array $lines, array $headings, ?array $commercial): never
    {
        $service = new OfficeCalcWorksheet($db);
        $records = $service->index($draft, $actor, $rights);
        $q = $db->prepare('SELECT o.title,r.id AS customer_id,r.display_name,r.street,r.postal_code,r.city FROM office_crm_opportunities o
            LEFT JOIN office_crm_relations r ON r.id=o.relation_id WHERE o.id=?');
        $q->execute([$deal]);
        $project = $q->fetch(PDO::FETCH_ASSOC);
        $state = (new OfficeCalcDraftCollaboration($db))->state($draft);
        if (!hash_equals($token,(new OfficeCalcDraftCollaboration($db))->token($state))) {
            http_response_code(409);
            exit('De calculatie is gewijzigd. Open het werkblad opnieuw.');
        }
        $identity = \Brebo\Office\Crm\OfficeCrmPrintIdentity::open($db);
        $cfg = [
            'actor'=>$actor,
            'issuer'=>$identity?->issuer()??[],
            'clientLogo'=>$identity?->logo((int)($project['customer_id']??0))??'',
            'address'=>['street'=>(string)($project['street']??''),'zip'=>(string)($project['postal_code']??''),'city'=>(string)($project['city']??'')],
            'draft'=>$draft, 'deal'=>(string)$deal, 'number'=>$number,
            'title'=>(string)($project['title']??('Deal '.$deal)), 'client'=>(string)($project['display_name']??''),
            'csrf'=>$csrf, 'token'=>$token, 'rates'=>[], 'next'=>1+(int)($records[0]['Revisie']??0),
            'existing'=>count($lines)>0,
            'stale'=>$records && (int)$records[0]['ID']!==(int)$state['sequence'],
        ];
        foreach ($rates as $rate) {
            if ((int)$rate['active']===1) $cfg['rates'][$rate['code']] = (float)$rate['hourly_rate'];
        }
        if (!$records && $lines && count($lines)+count($headings)<=250) {
            $fields = array_flip(['line_id','heading_id','description','quantity_decimal','unit','cost_components',
                'labor_norm','labor_hourly_rate','labor_rate_code','vat_percent','direct_total','rule_type',
                'price_source_type','building_element_id','material_loss_percent','extra_labor_hours']);
            $cfg['lines'] = array_map(static fn(array $r)=>array_intersect_key($r,$fields),$lines);
            $cfg['headings'] = $headings;
            $cfg['direct'] = (float)($state['version']['direct_cost']??0);
            $cfg['defaults'] = $commercial['defaults']??[];
            $cfg['custom'] = ($commercial['method']??'tail_costs')!=='tail_costs'
                || (float)($commercial['adjustment']??0)!==0.0 || !empty($state['commercial_line_overrides'])
                || !empty($state['commercial_recipe_overrides']) || !empty($commercial['ordered_tail_draft']);
        }
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        // OfficeNavigation decorates the standalone Calc marker with the shared
        // navigation, theme picker, account menu and theme styles exactly once.
        $head = '<link rel="stylesheet" href="/office-test/assets/office-forms.css">'.
            '<link rel="stylesheet" href="/office-test/assets/office-calculation.css">'.
            '<script type="application/json" id="cc-context" nonce="'.$nonce.'">'.
            json_encode($cfg, JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>'.
            '<script defer src="?draft_id='.$draft.'&amp;bouwcalc=reader"></script>'.
            '<script defer src="?draft_id='.$draft.'&amp;bouwcalc=app"></script>';
        header("Content-Security-Policy: default-src 'none'; script-src 'self' 'nonce-{$nonce}'; style-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        echo str_replace('<!--CC_HEAD-->', $head, file_get_contents(__DIR__.'/BouwCalc/sheet.html'));
        exit;
    }
}
