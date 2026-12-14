<?php
declare(strict_types=1);

/** Authorized native block-order read model; route owns authentication and writes. */
$blockOrderEscape = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$calcBlockOrderError = is_string($calcBlockOrderError ?? null) ? $calcBlockOrderError : '';
if (!is_array($calcBlockOrder ?? null) && $calcBlockOrderError === '') return;
echo '<details id="calc-block-order" class="calc-support-panel"'.($calcBlockOrderError!==''||($_POST['action']??'')==='move_calc_block'?' open':'').'><summary>Volgorde van recepten en losse regels</summary><section class="panel">';
if ($calcBlockOrderError !== '') echo '<p class="calc-alert" role="alert">'.$blockOrderEscape($calcBlockOrderError).'</p>';
if (!is_array($calcBlockOrder ?? null)) { echo '</section></details>'; return; }
if ($calcBlockOrder['blocks'] === []) { echo '<p>Nog geen recepten of regels om te verplaatsen.</p></section></details>'; return; }
echo '<p>Versleep een volledig recept of losse regel binnen of tussen eindparagrafen. Met Verplaatsen kies je dezelfde indeling zonder slepen. De subregels van een recept blijven bij elkaar.</p>';
$blockOrderCanMove = $calcBlockOrder['can_move'];
$blockOrderGroups = ['' => ['title' => 'Nog niet ingedeeld', 'heading_id' => '', 'target' => true, 'blocks' => []]];
foreach ($calcBlockOrder['headings'] as $blockOrderHeading) $blockOrderGroups[(string)$blockOrderHeading['id']] = [
    'title' => str_repeat('› ', max(0, (int)$blockOrderHeading['depth'] - 1)).$blockOrderHeading['heading_code'].' · '.$blockOrderHeading['title'],
    'heading_id' => (string)$blockOrderHeading['id'], 'target' => true, 'blocks' => [],
];
foreach ($calcBlockOrder['blocks'] as $blockOrderBlock) {
    $blockOrderGroupKey = $blockOrderBlock['heading_id'] === null ? '' : (string)$blockOrderBlock['heading_id'];
    if ($blockOrderBlock['heading_conflict'] || !isset($blockOrderGroups[$blockOrderGroupKey])) $blockOrderGroupKey = 'review';
    if (!isset($blockOrderGroups[$blockOrderGroupKey])) $blockOrderGroups[$blockOrderGroupKey] = ['title' => 'Bestaande indeling controleren', 'heading_id' => '', 'target' => false, 'blocks' => []];
    $blockOrderGroups[$blockOrderGroupKey]['blocks'][] = $blockOrderBlock;
}
foreach ($blockOrderGroups as $blockOrderGroupKey => $blockOrderGroup) {
    echo '<section class="calc-block-group"><h4>'.$blockOrderEscape($blockOrderGroup['title']).'</h4><ol class="calc-block-list"'
        .($blockOrderGroup['target'] ? ' data-block-list data-heading-id="'.$blockOrderEscape($blockOrderGroup['heading_id']).'"' : '').'>';
    foreach ($blockOrderGroup['blocks'] as $blockOrderBlock) {
        $blockOrderCurrentHeading = $blockOrderBlock['heading_conflict'] ? 'mixed' : ($blockOrderBlock['heading_id'] === null ? '' : (string)$blockOrderBlock['heading_id']);
        echo '<li class="calc-order-block" data-block-key="'.$blockOrderEscape($blockOrderBlock['key']).'" data-heading-id="'.$blockOrderEscape($blockOrderCurrentHeading).'"'
            .($blockOrderCanMove ? ' draggable="true"' : '').'><div class="calc-block-title">';
        if ($blockOrderCanMove) echo '<button type="button" class="calc-secondary-button" data-block-drag aria-label="'.$blockOrderEscape($blockOrderBlock['label'].' verslepen').'">↕</button> ';
        echo '<strong>'.$blockOrderEscape($blockOrderBlock['label']).'</strong> <span class="muted">'
            .($blockOrderBlock['type'] === 'recipe' ? 'Recept · '.(int)$blockOrderBlock['row_count'].' subregels' : 'Losse regel').'</span></div>';
        if ($blockOrderBlock['heading_conflict']) echo '<p class="calc-alert">Dit recept is over meerdere paragrafen verdeeld. Kies één eindparagraaf om het geheel samen te plaatsen.</p>';
        if ($blockOrderCanMove) {
            echo '<details><summary>Verplaatsen</summary><form method="post" action="'.$blockOrderEscape($workbenchUrl).'#calc-block-order" data-block-move-form>'
                .'<input type="hidden" name="action" value="move_calc_block"><input type="hidden" name="draft_id" value="'.(int)$draft.'">'
                .'<input type="hidden" name="csrf" value="'.$blockOrderEscape($csrf).'"><input type="hidden" name="expected_revision" value="'.$blockOrderEscape($calcBlockOrder['token']).'">'
                .'<input type="hidden" name="block_key" value="'.$blockOrderEscape($blockOrderBlock['key']).'">'
                .'<label>Eindparagraaf<select name="heading_id"><option value="">Nog niet ingedeeld</option>';
            foreach ($calcBlockOrder['headings'] as $blockOrderHeading) echo '<option value="'.(int)$blockOrderHeading['id'].'"'
                .(!$blockOrderBlock['heading_conflict'] && (int)$blockOrderHeading['id'] === $blockOrderBlock['heading_id'] ? ' selected' : '').'>'
                .$blockOrderEscape(str_repeat('› ', max(0, (int)$blockOrderHeading['depth'] - 1)).$blockOrderHeading['heading_code'].' · '.$blockOrderHeading['title']).'</option>';
            echo '</select></label><label>Positie<select name="before_block_key"><option value="">Achteraan deze eindparagraaf</option>';
            foreach ($calcBlockOrder['blocks'] as $blockOrderBefore) if ($blockOrderBefore['key'] !== $blockOrderBlock['key'] && !$blockOrderBefore['heading_conflict']) {
                echo '<option value="'.$blockOrderEscape($blockOrderBefore['key']).'" data-heading-id="'.$blockOrderEscape($blockOrderBefore['heading_id'] ?? '').'">Vóór '
                    .$blockOrderEscape($blockOrderBefore['label']).'</option>';
            }
            echo '</select></label><button type="submit">Blok verplaatsen</button></form></details>';
        }
        echo '</li>';
    }
    echo '</ol>';
    if ($blockOrderCanMove && $blockOrderGroup['target']) echo '<div class="calc-block-end" data-block-end data-heading-id="'.$blockOrderEscape($blockOrderGroup['heading_id']).'">Hier achteraan plaatsen</div>';
    echo '</section>';
}
echo '<p id="calc-block-order-status" role="status" aria-live="polite"></p></section></details>';
