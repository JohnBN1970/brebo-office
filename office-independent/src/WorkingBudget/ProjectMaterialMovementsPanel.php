<?php
declare(strict_types=1);
namespace Brebo\Office\WorkingBudget;

/** Existing authorized project work-budget panel; no standalone route. */
final class ProjectMaterialMovementsPanel
{
    public static function render(array $view,bool $canManage,string $csrf):string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $qty=static fn(?int $n):string=>$n===null?'Niet geregistreerd':str_replace('.',',',bcdiv((string)$n,'1000',3));
        $label=['consume'=>'Verbruikt','return'=>'Retour uit project','reverse'=>'Correctie'];
        $html='<section class="office-budget-execution" id="materiaalverbruik"><h3>Verbruik en retour</h3><p>Registreer het werkelijk verbruikte of teruggegeven deel van een bestaande ontvangst. Niet verantwoord betekent alleen: nog geen verbruik- of retourregistratie; het is geen gecontroleerde voorraad. Retourregistratie boekt geen magazijnvoorraad of leverancierscredit. Verbruikskosten blijven onbekend.</p>';
        if($view['rows']===[])return $html.'<p>Geen gekoppelde materiaalontvangsten beschikbaar.</p></section>';
        $formAllowed=$canManage&&preg_match('/^[a-f0-9]{64}$/Di',$csrf)===1;
        $html.='<h4>Registratie per ontvangst</h4>';
        foreach($view['rows'] as $row){
            $html.='<details><summary>'.$e($row['article_code'].' · '.$row['unit'].' · ontvangst #'.$row['receipt_id'].' · begroting #'.$row['baseline_id']).'</summary>'
                .'<p>'.$e($row['specification']).' · bronregel '.$e($row['source_line_id']).' · '.$e($row['received_at']).'.'
                .($row['building_id']===null?'':' Gebouw #'.$e($row['building_id']).'.').($row['zone_id']===null?'':' Zone #'.$e($row['zone_id']).'.').'</p><dl>'
                .'<dt>Ontvangen</dt><dd>'.$e($qty($row['received_milli'])).'</dd>'
                .'<dt>Verbruikt geregistreerd</dt><dd>'.$e($qty($row['consumed_milli'])).'</dd>'
                .'<dt>Retour geregistreerd</dt><dd>'.$e($qty($row['returned_milli'])).'</dd>'
                .'<dt>Nog niet verantwoord</dt><dd>'.$e($qty($row['unaccounted_milli'])).'</dd></dl>';
            $common='<input type="hidden" name="material_movement" value="record"><input type="hidden" name="receipt_id" value="'.$e($row['receipt_id']).'"><input type="hidden" name="source_hash" value="'.$e($row['source_sha256']).'"><input type="hidden" name="csrf" value="'.$e($csrf).'">';
            if($formAllowed&&$row['unaccounted_milli']>0){
                $html.='<form method="post" class="office-dossier-form">'.$common.'<input type="hidden" name="request_key" value="'.bin2hex(random_bytes(32)).'">'
                    .'<label>Registratie<select name="kind"><option value="consume">Werkelijk verbruikt</option><option value="return">Werkelijk retour</option></select></label>'
                    .'<label>Hoeveelheid ('.$e($row['unit']).')<input required name="quantity" inputmode="decimal" maxlength="17"></label>'
                    .'<label>Controleerbare bron / toelichting<input required name="note" maxlength="500"></label>'
                    .'<label><input type="checkbox" name="confirmed" value="yes" required> Deze materiaalbeweging is daadwerkelijk uitgevoerd en gecontroleerd.</label>'
                    .'<button type="submit">Registreren</button></form>';
            }
            if($row['events']!==[]){
                $html.='<table><thead><tr><th>Registratie</th><th>Hoeveelheid</th><th>Bron / toelichting</th><th>Correctie</th></tr></thead><tbody>';
                foreach($row['events'] as $event){
                    $html.='<tr><td>#'.$e($event['id']).' '.$e($label[$event['kind']]).'<br>'.$e($event['recorded_at']).' · gebruiker #'.$e($event['created_by']).'</td>'
                        .'<td>'.$e($qty($event['quantity_milli'])).'</td><td>'.$e($event['note']).'</td><td>';
                    if($event['reverses_id']!==null)$html.='Corrigeert #'.$e($event['reverses_id']);
                    elseif(isset($row['active'][$event['id']])&&$formAllowed){
                        $html.='<details><summary>Corrigeren</summary><form method="post" class="office-dossier-form">'.$common
                            .'<input type="hidden" name="request_key" value="'.bin2hex(random_bytes(32)).'"><input type="hidden" name="kind" value="reverse"><input type="hidden" name="reverses_id" value="'.$e($event['id']).'">'
                            .'<label>Reden<input name="note" required maxlength="500"></label><label><input type="checkbox" name="confirmed" value="yes" required> Deze registratie volledig terugdraaien</label><button type="submit">Correctie vastleggen</button></form></details>';
                    }elseif(!isset($row['active'][$event['id']]))$html.='Gecorrigeerd';
                    $html.='</td></tr>';
                }
                $html.='</tbody></table>';
            }
            $html.='</details>';
        }
        $html.='<h4>Nacalculatie per exacte materiaalbron</h4><p>Geregistreerd tot nu toe, geen eindverbruik of norm. Alleen vergelijkbare vastgelegde hoeveelheid en eenheid worden naast het budget gezet. Eerdere begrotingen blijven apart.</p><div class="office-budget-execution__scroll"><table><thead><tr><th>Begroting / bronregel</th><th>Artikel</th><th>Begroot</th><th>Verbruikt geregistreerd</th><th>Verschil t.o.v. totaalbudget</th><th>Ontvangsten met verbruik</th></tr></thead><tbody>';
        foreach($view['groups'] as $g){
            $html.='<tr><td>#'.$e($g['baseline_id']).' / '.$e($g['source_line_id']).'</td><td>'.$e($g['article_code'].' · '.$g['unit']).'</td>'
                .'<td>'.$e($g['budget_quantity']??'Niet vergelijkbaar').'</td><td>'.$e($qty($g['consumed_milli'])).'</td>'
                .'<td>'.$e($g['difference_quantity']??'Niet vastgesteld').'</td><td>'.$e($g['receipts_with_consumption'].' / '.$g['receipt_count']).'</td></tr>';
        }
        return $html.'</tbody></table></div></section>';
    }
}
