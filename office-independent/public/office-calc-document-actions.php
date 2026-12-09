<?php
declare(strict_types=1);
// Included only after the existing actor, origin, CSRF and draft guards.
if (!isset($action,$actor,$draft,$workbenchUrl) || !in_array($action,['propose_document_takeoff','publish_document_takeoff'],true)) return;
if ($documentTakeoff===null) throw new DomainException('Documentopname is nog niet beschikbaar.');
if ($action==='propose_document_takeoff') {
    $building=$_POST['takeoff_building_id']??null;$ids=$_POST['document_ids']??null;
    if (!is_string($building)||!preg_match('/^[1-9][0-9]{0,17}$/D',$building)||!is_array($ids)) throw new DomainException('Selecteer een gebouw en bestaande documenten.');
    foreach ($ids as $id) if (!is_string($id)||!preg_match('/^[1-9][0-9]{0,17}$/D',$id)) throw new DomainException('Ongeldige documentselectie.');
    $proposal=$documentTakeoff->propose($actor,$draft,(int)$building,array_map('intval',$ids),(string)($_POST['expected_revision']??''));
    if (count($_SESSION['calc_document_reviews'])>=5) array_shift($_SESSION['calc_document_reviews']);
    $_SESSION['calc_document_reviews'][$proposal['id']]=$proposal;
    header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&takeoff_building_id='.(int)$building.'&document_review='.$proposal['id'].'#calc-documents',true,303);exit;
}
$token=$_POST['document_review']??null;
if (($_POST['document_review_complete']??null)!=='1'||!is_string($token)||!preg_match('/^[a-f0-9]{32}$/D',$token)||!is_array($_POST['document_rows']??null)) throw new DomainException('De documentreview is onvolledig verzonden.');
$proposal=$_SESSION['calc_document_reviews'][$token]??null;
if (!is_array($proposal)) throw new DomainException('De documentreview is verlopen. Lees de bron opnieuw in.');
$selected=[];
foreach ($_POST['document_rows'] as $index=>$row) {
    if (!is_array($row)||($row['reviewed']??'')!=='1') continue;
    $target=$row['target']??'';
    if (!is_string($target)) throw new DomainException('Ongeldige bouwdeelkeuze.');
    if ($target!=='') {
        if (!preg_match('/^([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D',$target,$match)) throw new DomainException('Ongeldige bouwdeelrevisie.');
        $row['target_id']=$match[1];$row['target_revision']=$match[2];
    }
    $selected[$index]=$row;
}
$documentTakeoff->publish($actor,$draft,$proposal,$selected,(string)($_POST['document_review_reason']??''));
unset($_SESSION['calc_document_reviews'][$token]);
header('Location: '.$workbenchUrl.'?draft_id='.$draft.'&takeoff_building_id='.(int)$proposal['building_id'].'&document_receipt='.$proposal['id'].'#calc-documents',true,303);exit;
