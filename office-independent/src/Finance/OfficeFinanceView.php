<?php

declare(strict_types=1);

namespace Brebo\Office\Finance;

use Brebo\Office\Intake\OfficeMount;

final class OfficeFinanceView {
  public const QUEUES = [
    'to_code'=>'Te coderen', 'blocked'=>'Geblokkeerd', 'to_match'=>'Te matchen',
    'release_ready'=>'Vrijgave voorbereiden', 'to_approve'=>'Ter goedkeuring', 'ready_to_pay'=>'Goedgekeurde vrijgave',
  ];

  private static function e(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }
  private static function money(mixed $value): string { return '€ ' . number_format((float)$value, 2, ',', '.'); }
  private static function date(mixed $value): string {
    if ($value === null || $value === '' || $value === 0 || $value === '0') return '—';
    return ctype_digit((string)$value) ? gmdate('d-m-Y', (int)$value) : self::e($value);
  }

  /** Native, accessible graphical management overview. */
  private static function overview(array $data, callable $url): string {
    require_once __DIR__.'/OfficeFinanceDashboard.php';
    return OfficeFinanceDashboard::render($data,$url);
  }

  public static function render(array $data, string $view = 'dashboard', string $queue = '', int $page = 1, string $search = ''): string {
    $e = self::e(...);
    $project = $data['project'] ?? null;
    $url = static fn(string $name, array $query = []): string => OfficeMount::route($name, ($project === null ? [] : ['project_id'=>(int)$project['office_project_id']]) + $query);
    $home = $e(OfficeMount::route('home'));
    $dashboard = $e($url('finance'));
    $payments = $e($url('finance/betaalcentrum'));
    $newInvoice = $e($url('finance/nieuw'));
    $centerEnabled = OfficeMount::isTest() && getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled';
    $html = '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Finance · BREBO Office</title>'.(OfficeMount::isTest()?'<link rel="stylesheet" href="/office-test/assets/office-finance.css" data-office-finance-style="central"><link rel="stylesheet" href="/office-test/assets/office-finance-dashboard.css">':'<style data-office-finance-style="central">'.file_get_contents(__DIR__.'/../../resources/office-finance.css').'</style>').'</head><body>';
    if (OfficeMount::isTest()) $html .= '<div class="notice" role="status">TESTOMGEVING — ' . (getenv('OFFICE_FINANCE_SOURCE_KIND') === 'live_read_only' ? 'echte Finance-bron, uitsluitend lezen' : 'geen productiegegevens') . '</div>';
    $html .= '<div class="shell"><aside><strong>BREBO Office</strong><nav aria-label="Hoofdnavigatie"><a href="'.$home.'">Mijn werkplek</a><a href="'.$dashboard.'" aria-current="page">Finance</a></nav></aside><main><nav aria-label="Finance"><a href="'.$dashboard.'">Overzicht</a><a href="'.$payments.'">'.($centerEnabled?'Bank':'Betaalcentrum').'</a>'.($centerEnabled?'<a href="/office-test/finance/administratie?tab=purchases">Inkoopfacturen</a>':'<a href="'.$newInvoice.'">Nieuwe inkoopfactuur</a>').''.(getenv('OFFICE_SALES_ENABLED')==='enabled'?'<a href="/office-test/finance/verkoop">Verkoopfacturen</a>':'').(getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'?'<a href="/office-test/finance/administratie">Administratie</a>':'').'</nav><h1>'.($view === 'new' ? 'Nieuwe inkoopfactuur' : ($view === 'invoice' ? 'Factuurcontrole' : ($view === 'payments' ? ($centerEnabled?'Bank':'Betaalcentrum') : 'Finance'))).'</h1>';
    $html .= '<p class="muted">' . ($project === null ? 'Facturen en betaalcontrole voor jouw toegankelijke projecten.' : 'Project: ' . $e($project['title'])) . '</p>';
    if ($view === 'dashboard' && OfficeMount::isTest()) $html .= self::overview($data, $url);
    if ($view === 'dashboard' && OfficeMount::isTest()) return $html . '</main></div></body></html>';
    if ($view === 'payments' && OfficeMount::isTest() && $project===null && ($data['bank_read_allowed'] ?? false) === true) {
      $html .= OfficeFinanceBankPanel::render($data['bank_snapshot'] ?? null,$data['bank_reference_check']??null,$data['bank_link_review']??null,$data['finance_script_nonce']??null,$data['bank_match_results']??null);
    }
    if ($view === 'payments' && $centerEnabled && !empty($data['finance_unlinked_project'])) {
      if ($project===null && ($data['bank_read_allowed'] ?? false) !== true) {
        $message = ($data['bank_read_state'] ?? null)==='disabled' && OfficeMount::isTest()
          ? 'Bankinzage is toegestaan, maar de bankkoppeling is nog niet geactiveerd in Office-test.'
          : 'Bankgegevens zijn voor jouw account niet beschikbaar.';
        $html .= '<p role="status">'.$e($message).'</p>';
      }
      $html .= '<section><h2>Facturen verwerken</h2><p>Inkoopfacturen controleren, boeken en betalingen registreren doe je bij de betreffende factuur.</p><p><a href="/office-test/finance/administratie?tab=purchases">Inkoopfacturen openen</a> · <a href="/office-test/finance/verkoop">Verkoopfacturen openen</a></p></section>';
      return $html . '</main></div></body></html>';
    }
    if ($view === 'dossier') {
      $dossier = $data['registered_dossier'] ?? null;
      if (!is_array($dossier)) {
        throw new \OutOfBoundsException('Factuur niet beschikbaar');
      }

      
      $html .= '<nav class="finance-dossier-actions" aria-label="Factuuracties"><a href="/office-test/finance/administratie?tab=purchases">Terug naar inkoopregister</a><a href="'.$e($url('finance/administratie',['tab'=>'purchases','purchase'=>(int)$dossier['invoice']['id']])).'">Boekingscontrole</a></nav><div class="finance-dossier-layout">';
      $html .= '<div class="finance-dossier-pdf"><section><h2>Originele factuur</h2>';
      if (count($dossier['documents']) === 1) {
        $pdfUrl = $url('finance/dossier', [
          'id' => (int)$dossier['invoice']['id'],
          'document' => 1
        ]);
        $html .= '<iframe title="Originele inkoopfactuur" src="'.$e($pdfUrl).'"></iframe>';
        $html .= '<p><a href="'.$e($pdfUrl).'" target="_blank" rel="noopener noreferrer">Open PDF in nieuw tabblad</a></p>';
      } else {
        $html .= '<p>Geen enkelvoudig document beschikbaar voor voorbeeldweergave.</p>';
      }
      $html .= '</section></div><div class="finance-dossier-details">';
      $invoice = $dossier['invoice'];
      if(!empty($data['can_bank_match']))$html.='<p><a href="/office-test/finance/betaalcentrum?match_type=draft&amp;match_id='.(int)$invoice['id'].'#bank-matches">Zoek bankmutaties bij dit inkoopdocument / bon</a></p>';
      $html .= '<section><h2>Inkoopfactuur '.$e($invoice['invoice_number']).'</h2>';
      $html .= '<p class="muted">Office-test · Concept · Niet geboekt of betaalbaar.</p><div class="finance-dossier-total"><span>Factuurtotaal incl. btw</span><strong>'.$e($invoice['currency']??'EUR').' '.$e(number_format((float)$invoice['total'],2,',','.')).'</strong></div>';
      if(!empty($data['can_import_materials']))$html.='<p><a href="'.$e(OfficeMount::route('materialen',['invoice_id'=>(int)$invoice['id']])).'">Materiaalregels naar de vaste prijslijst</a></p>';
      if (!empty($data['can_edit_dossier'])) {
      $html .= '<form method="post" action="'.$e($url('finance/dossier', ['id'=>(int)$invoice['id']])).'">';
      $html .= '<input type="hidden" name="csrf" value="'.$e($data['upload_csrf'] ?? '').'">';
      $html .= '<input type="hidden" name="action" value="save_header"><div class="finance-dossier-header-grid">';
      foreach ([
        'supplier_name' => 'Leverancier',
        'invoice_number' => 'Factuurnummer',
        'invoice_date' => 'Factuurdatum',
        'due_date' => 'Vervaldatum'
      ] as $field => $label) {
        $type = in_array($field, ['invoice_date','due_date'], true) ? 'date' : 'text';
        $required = in_array($field, ['supplier_name','invoice_number'], true) ? ' required' : '';
        $html .= '<div><label for="dossier-'.$field.'">'.$e($label).'</label>';
        $html .= '<input id="dossier-'.$field.'" name="'.$field.'" type="'.$type.'" value="'.$e($invoice[$field] ?? '').'"' .$required.'></div>';
      }
      $html .= '</div><p><button type="submit">Opslaan als concept</button></p>';
      $html .= '</form>';
      } else {
        $html .= '<p><strong>Leverancier:</strong> '.$e($invoice['supplier_name']).'</p>';
        $html .= '<p><strong>Factuurnummer:</strong> '.$e($invoice['invoice_number']).'</p>';
        $html .= '<p><strong>Factuurdatum:</strong> '.self::date($invoice['invoice_date']).'</p>';
        $html .= '<p><strong>Vervaldatum:</strong> '.self::date($invoice['due_date']).'</p>';
      }
      $html .= '<p><strong>Project(en):</strong> '.$e(implode(', ', $invoice['project_ids'])).'</p>';
      $html .= '<p><strong>Exclusief btw:</strong> '.self::money($invoice['subtotal']).'</p>';
      $html .= '<p><strong>Btw:</strong> '.self::money($invoice['vat_total']).'</p>';
      $html .= '<p><strong>Inclusief btw:</strong> '.self::money($invoice['total']).'</p></section>';

      $html .= '<section><h2>Factuurregels</h2>';
      if (!empty($data['can_edit_dossier'])) {
        $html .= '<form method="post" action="'.$e($url('finance/dossier', ['id'=>(int)$invoice['id']])).'">';
        $html .= '<input type="hidden" name="csrf" value="'.$e($data['upload_csrf'] ?? '').'">';
        $html .= '<input type="hidden" name="action" value="save_lines">';
      }
      if (!empty($data['can_edit_dossier'])) {
        $html .= '<div class="finance-bulk-project">';
        $html .= '<label for="finance-bulk-project">Project voor geselecteerde regels</label> ';
        $html .= '<select id="finance-bulk-project">';
        $html .= '<option value="">Kies een project</option>';
        foreach (($data['editable_projects'] ?? []) as $project) {
          $projectId = (int)$project['office_project_id'];
          $html .= '<option value="'.$projectId.'">'.$e($project['title']).' (#'.$projectId.')</option>';
        }
        $html .= '</select> ';
        $html .= '<button type="button" id="finance-bulk-all">Toepassen op alle regels</button> ';
        $html .= '<button type="button" id="finance-bulk-apply">Toepassen op selectie</button>';
        $html .= '</div>';
      }
      $html .= '<div class="table"><table>';
      $html .= '<thead><tr>';
      if (!empty($data['can_edit_dossier'])) {
        $html .= '<th><input type="checkbox" id="finance-select-all" aria-label="Alles selecteren"></th>';
      }
      $html .= '<th>Omschrijving</th><th>Aantal</th><th>Eenheid</th><th>Prijs</th><th>Netto</th><th>Btw %</th><th>Project</th></tr></thead><tbody>';
      foreach ($dossier['lines'] as $line) {
        $html .= '<tr>';
        if (!empty($data['can_edit_dossier'])) {
          $html .= '<td><input type="checkbox" class="finance-line-select" aria-label="Regel selecteren"></td>';
          $prefix = 'lines['.(int)$line['id'].']';
          foreach ([
            'description' => ['text', $line['description']],
            'quantity' => ['number', $line['quantity']],
            'unit' => ['text', $line['unit'] ?? ''],
            'unit_price' => ['number', $line['unit_price']],
          ] as $field => $definition) {
            [$type, $value] = $definition;
            $step = $field === 'quantity' ? ' step="0.001" min="0"' :
                    ($field === 'unit_price' ? ' step="0.01" min="0"' : '');
            $html .= '<td><input aria-label="'.$e($field).'" type="'.$type.'" name="'.$e($prefix.'['.$field.']').'" value="'.$e($value).'"'.$step.' required></td>';
          }
          $html .= '<td>'.self::money($line['net_amount']).'</td>';
          $html .= '<td><input aria-label="Btw-percentage" type="number" min="0" max="100" step="0.001" name="'.$e($prefix.'[vat_rate]').'" value="'.$e($line['vat_rate']).'" required></td>';
          $html .= '<td><select aria-label="Project" name="'.$e($prefix.'[office_project_id]').'" required>';
          foreach (($data['editable_projects'] ?? []) as $project) {
            $projectId = (int)$project['office_project_id'];
            $selected = $projectId === (int)$line['office_project_id'] ? ' selected' : '';
            $html .= '<option value="'.$projectId.'"'.$selected.'>'.$e($project['title']).' (#'.$projectId.')</option>';
          }
          $html .= '</select></td>';
        } else {
          $html .= '<td>'.$e($line['description']).'</td>';
          $html .= '<td>'.$e($line['quantity']).'</td>';
          $html .= '<td>'.$e($line['unit']).'</td>';
          $html .= '<td>'.self::money($line['unit_price']).'</td>';
          $html .= '<td>'.self::money($line['net_amount']).'</td>';
          $html .= '<td>'.$e($line['vat_rate']).'%</td>';
          $html .= '<td>'.$e($line['office_project_id']).'</td>';
        }
        $html .= '</tr>';
      }
      $html .= '</tbody></table></div>';
      if (!empty($data['can_edit_dossier'])) {
        $html .= '<script nonce="'.$e($data['finance_script_nonce'] ?? '').'">
        (function () {
          function initializeBulkProjects() {
            const bulk = document.getElementById("finance-bulk-project");
            const apply = document.getElementById("finance-bulk-apply");
            const applyAll = document.getElementById("finance-bulk-all");
            const all = document.getElementById("finance-select-all");
            if (!bulk || !apply || !all) return;

            const table = all.closest("table");
            if (!table) return;
            const boxes = Array.from(table.querySelectorAll(".finance-line-select"));

            all.addEventListener("change", function () {
              boxes.forEach(function (box) {
                box.checked = all.checked;
              });
              all.indeterminate = false;
            });

            boxes.forEach(function (box) {
              box.addEventListener("change", function () {
                all.checked = boxes.length > 0 && boxes.every(function (item) {
                  return item.checked;
                });
                all.indeterminate = !all.checked && boxes.some(function (item) {
                  return item.checked;
                });
              });
            });

            if (applyAll) {
              applyAll.addEventListener("click", function () {
                if (!bulk.value) {
                  alert("Kies eerst een project.");
                  return;
                }
                boxes.forEach(function (box) {
                  const row = box.closest("tr");
                  if (!row) return;
                  const project = Array.from(row.querySelectorAll("select")).find(
                    function (element) {
                      return element.name.endsWith("[office_project_id]");
                    }
                  );
                  if (project) project.value = bulk.value;
                });
              });
            }

            apply.addEventListener("click", function () {
              if (!bulk.value) {
                alert("Kies eerst een project.");
                return;
              }

              const selected = boxes.filter(function (box) {
                return box.checked;
              });

              if (!selected.length) {
                alert("Selecteer eerst minimaal een factuurregel.");
                return;
              }

              let changed = 0;
              selected.forEach(function (box) {
                const row = box.closest("tr");
                if (!row) return;
                const project = Array.from(row.querySelectorAll("select")).find(
                  function (element) {
                    return element.name.endsWith("[office_project_id]");
                  }
                );
                if (project) {
                  project.value = bulk.value;
                  changed++;
                }
              });

              if (changed !== selected.length) {
                alert("Niet alle projectvelden zijn gevonden.");
              }
            });
          }

          if (document.readyState === "loading") {
            document.addEventListener("DOMContentLoaded", initializeBulkProjects);
          } else {
            initializeBulkProjects();
          }
        })();
        </script>';
      }
      if (!empty($data['can_edit_dossier'])) {
        $html .= '<p><button type="button" id="finance-add-line">+ Regel toevoegen</button> ';
        $html .= '<button type="button" id="finance-remove-lines">Geselecteerde regels verwijderen</button></p>';
        $html .= '<div id="finance-deleted-lines"></div>';

        $lineActionsScript = <<<'JS'
(function () {
  function initializeLineActions() {
    const add = document.getElementById("finance-add-line");
    const remove = document.getElementById("finance-remove-lines");
    const deleted = document.getElementById("finance-deleted-lines");
    const all = document.getElementById("finance-select-all");
    if (!add || !remove || !deleted || !all) return;

    const table = all.closest("table");
    const body = table && table.querySelector("tbody");
    const bulk = document.getElementById("finance-bulk-project");
    if (!body || !bulk) return;

    let nextIndex = 0;

    function cellWithInput(prefix, field, type, attrs) {
      const td = document.createElement("td");
      const input = document.createElement("input");
      input.type = type;
      input.name = prefix + "[" + field + "]";
      input.required = true;
      input.setAttribute("aria-label", field);
      Object.entries(attrs || {}).forEach(function (entry) {
        input.setAttribute(entry[0], entry[1]);
      });
      td.appendChild(input);
      return td;
    }

    add.addEventListener("click", function () {
      const prefix = "new_lines[" + nextIndex++ + "]";
      const tr = document.createElement("tr");
      tr.dataset.newLine = "1";

      const selectCell = document.createElement("td");
      const checkbox = document.createElement("input");
      checkbox.type = "checkbox";
      checkbox.className = "finance-line-select";
      checkbox.setAttribute("aria-label", "Regel selecteren");
      selectCell.appendChild(checkbox);
      tr.appendChild(selectCell);

      tr.appendChild(cellWithInput(prefix, "description", "text"));
      tr.appendChild(cellWithInput(prefix, "quantity", "number",
        {step: "0.001", min: "0", value: "1"}));
      tr.appendChild(cellWithInput(prefix, "unit", "text"));
      tr.appendChild(cellWithInput(prefix, "unit_price", "number",
        {step: "0.01", min: "0", value: "0"}));

      const net = document.createElement("td");
      net.textContent = "Na opslaan";
      tr.appendChild(net);

      tr.appendChild(cellWithInput(prefix, "vat_rate", "number",
        {step: "0.001", min: "0", max: "100", value: "21"}));

      const projectCell = document.createElement("td");
      const project = document.createElement("select");
      project.name = prefix + "[office_project_id]";
      project.required = true;

      Array.from(bulk.options).forEach(function (option) {
        if (option.value) project.appendChild(option.cloneNode(true));
      });

      if (bulk.value) project.value = bulk.value;
      projectCell.appendChild(project);
      tr.appendChild(projectCell);

      body.appendChild(tr);
      tr.querySelector('input[name$="[description]"]').focus();
    });

    remove.addEventListener("click", function () {
      const selected = Array.from(
        body.querySelectorAll(".finance-line-select:checked")
      );

      if (!selected.length) {
        alert("Selecteer eerst een of meer regels.");
        return;
      }

      if (!confirm("Geselecteerde regels verwijderen bij opslaan?")) return;

      selected.forEach(function (checkbox) {
        const tr = checkbox.closest("tr");
        if (!tr) return;

        if (tr.dataset.newLine === "1") {
          tr.remove();
          return;
        }

        const input = tr.querySelector('input[name^="lines["]');
        const match = input && /^lines\[(\d+)\]/.exec(input.name);
        if (!match) return;

        const hidden = document.createElement("input");
        hidden.type = "hidden";
        hidden.name = "delete_lines[" + match[1] + "]";
        hidden.value = "1";
        deleted.appendChild(hidden);
        tr.remove();
      });

      all.checked = false;
      all.indeterminate = false;
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initializeLineActions);
  } else {
    initializeLineActions();
  }
})();
JS;

        $html .= '<script nonce="'.$e($data['finance_script_nonce'] ?? '').'">'.$lineActionsScript.'</script>';
      }
      if (!empty($data['can_edit_dossier'])) {
        $html .= '<p class="muted">Totalen worden bij opslaan opnieuw berekend. De originele PDF verandert niet.</p>';
        $html .= '<p><button type="submit">Factuurregels opslaan als concept</button></p></form>';
      }
      $html .= '</section>';

      $html .= '<section><h2>Documenten</h2>';
      $html .= '<p>'.count($dossier['documents']).' document(en) geregistreerd.</p>';
      if (count($dossier['documents']) === 1) {
        $documentUrl = $url('finance/dossier', [
          'id' => (int)$invoice['id'],
          'document' => 1
        ]);
        $html .= '<p><a href="'.$e($documentUrl).'" target="_blank" rel="noopener noreferrer">Originele factuur bekijken (PDF)</a></p>';
      }
      $html .= '</section>';

      $html .= '<section><h2>Vragen en opmerkingen</h2>';
      if (($data['invoice_questions_unavailable'] ?? false) === true) {
        $html .= '<p role="status">Vragen en opmerkingen zijn tijdelijk niet beschikbaar. De status van bestaande vragen kan niet worden gecontroleerd.</p>';
      } else {
      foreach (($data['invoice_questions'] ?? []) as $question) {
        $html .= '<p><strong>'.$e($question['subject']).'</strong> · '
          .$e($question['question_type'] === 'blocking_question'
            ? 'Blokkerende vraag' : 'Opmerking')
          .' · '.$e($question['status']).'</p>';

        foreach (($question['messages'] ?? []) as $message) {
          $html .= '<div class="question-message">';
          $html .= '<p>'.$e($message['message']).'</p>';
          $html .= '<small>'
            .$e($message['author_name'] ?? $message['operator_id'])
            .' · '.$e($message['created_nl'] ?? $message['created_at'])
            .'</small>';
          $html .= '</div>';
        }

        if (($question['status'] ?? '') === 'open') {
          $html .= '<form method="post" action="'
            .$e($url('finance/dossier', ['id'=>(int)$invoice['id']])).'">';
          $html .= '<input type="hidden" name="csrf" value="'
            .$e($data['upload_csrf'] ?? '').'">';
          $html .= '<input type="hidden" name="action" value="reply_question">';
          $html .= '<input type="hidden" name="question_id" value="'
            .$e($question['id']).'">';
          $html .= '<label>Antwoord <textarea name="message" required maxlength="10000"></textarea></label>';
          $html .= '<button type="submit">Beantwoorden</button>';
          $html .= '</form>';
        }
      }
      if (empty($data['invoice_questions'])) {
        $html .= '<p>Er zijn nog geen vragen of opmerkingen.</p>';
      }
      if (!empty($data['can_edit_dossier'])) {
        $html .= '<form method="post" action="'
          .$e($url('finance/dossier', ['id'=>(int)$invoice['id']])).'">';
        $html .= '<input type="hidden" name="csrf" value="'
          .$e($data['upload_csrf'] ?? '').'">';
        $html .= '<input type="hidden" name="action" value="create_question">';
        $html .= '<label>Onderwerp <input name="subject" required maxlength="255"></label>';
        $html .= '<label>Bericht <textarea name="message" required maxlength="10000"></textarea></label>';
        $html .= '<label>Soort <select name="question_type">'
          .'<option value="blocking_question">Blokkerende vraag</option>'
          .'<option value="remark">Opmerking</option></select></label>';
        $html .= '<label>Ontvanger <select name="recipient_id" required>';
        foreach (($data['question_recipients'] ?? []) as $recipientId) {
          $html .= '<option value="'.$e($recipientId).'">Medewerker '
            .$e($recipientId).'</option>';
        }
        $html .= '</select></label>';
        $html .= '<button type="submit">Vraag of opmerking plaatsen</button></form>';
      }
      }
      $html .= '</section>';

      $html .= '<section><h2>Audittrail</h2>';
      foreach ($dossier['events'] as $event) {
        $html .= '<p>'.$e($event['event_type']).' · '.$e($event['operator_id']).'</p>';
      }
      $html .= '</section>';

      $html .= '</div></div>';
      return $html . '</main></div></body></html>';
    }
    if ($view === 'draft') return $html . self::draft($data) . '</main></div></body></html>';
    if ($view === 'new') return $html . self::newInvoice($data) . '</main></div></body></html>';
    if ($view === 'invoice') return $html . self::invoice($data) . '</main></div></body></html>';
    if (!empty($data['finance_unlinked_project'])) {
      $html .= '<p role="status"><strong>Nog geen financiële bron gekoppeld.</strong> De getoonde nulbedragen betekenen niet dat de financiële administratie compleet is.</p>';
    }
    $count = array_sum($data['counts']);
    $amount = array_sum(array_map('floatval', $data['amounts_inc_vat']));
    $html .= '<p class="muted">Bron: Finance-inkoopfacturen · Peildatum: '.$e(gmdate('d-m-Y H:i', $data['generated_at'])).' UTC · Bedragen inclusief btw.</p>';
    if (OfficeMount::isTest()) {
    $html .= '<div class="cards"><div class="card">Open facturen<strong>'.$count.'</strong>'.self::money($amount).'</div><div class="card">Geblokkeerd<strong>'.$data['counts']['blocked'].'</strong>'.self::money($data['amounts_inc_vat']['blocked']).'</div><div class="card"><a href="'.$e($url('finance/betaalcentrum', ['queue'=>'to_approve'])).'">Ter goedkeuring</a><strong>'.$data['counts']['to_approve'].'</strong>'.self::money($data['amounts_inc_vat']['to_approve']).'</div><div class="card"><a href="'.$e($url('finance/betaalcentrum', ['queue'=>'ready_to_pay'])).'">Goedgekeurde vrijgave</a><strong>'.$data['counts']['ready_to_pay'].'</strong>'.self::money($data['amounts_inc_vat']['ready_to_pay']).'<small>Geen bewijs van bankbetaling.</small></div></div>';
    } else {
    $html .= '<div class="cards"><div class="card">Open facturen<strong>'.$count.'</strong>'.self::money($amount).'</div><div class="card">Geblokkeerd<strong>'.$data['counts']['blocked'].'</strong>'.self::money($data['amounts_inc_vat']['blocked']).'</div><div class="card">Ter goedkeuring<strong>'.$data['counts']['to_approve'].'</strong>'.self::money($data['amounts_inc_vat']['to_approve']).'</div></div>';
    }
    if ($view !== 'payments') {
      if (isset($data['registered_drafts'])) {
        $html .= '<section><h2>Geregistreerde conceptfacturen</h2>';
        $html .= '<p class="muted">Office-test · Niet goedgekeurd, geboekt of betaalbaar.</p>';
        if ($data['registered_drafts'] === []) {
          $html .= '<p>Geen toegankelijke conceptfacturen gevonden.</p>';
        } else {
          $html .= '<div class="table"><table><thead><tr><th>Leverancier</th><th>Factuurnummer</th><th>Datum</th><th>Project(en)</th><th>Inclusief btw</th><th>Status</th></tr></thead><tbody>';
          foreach ($data['registered_drafts'] as $draftRow) {
            $projectLabels = implode(', ', array_map(
              static fn(int $id): string => (string)$id,
              $draftRow['project_ids']
            ));
            $html .= '<tr><td>'.$e($draftRow['supplier_name']).'</td><td>'.'<a href="'.$e($url('finance/dossier', ['id'=>(int)$draftRow['id']])).'">'.$e($draftRow['invoice_number']).'</a></td><td>'.self::date($draftRow['invoice_date']).'</td><td>'.$e($projectLabels).'</td><td class="amount">'.self::money($draftRow['total']).'</td><td>Concept</td></tr>';
          }
          $html .= '</tbody></table></div>';
        }
        $html .= '</section>';
      }
      $html .= '<section><h2>Werkvoorraad</h2><p>Volg codering, matching en vrijgave vanuit het Betaalcentrum.</p><nav class="queues">';
      foreach (self::QUEUES as $key=>$label) $html .= '<a href="'.$e($url('finance/betaalcentrum',['queue'=>$key])).'">'.$e($label).' ('.$data['counts'][$key].')</a>';
      return $html . '</nav><p>Dit overzicht toont bestaande controlestatussen. Betalingen en wijzigingen zijn hier nog niet beschikbaar.</p></section></main></div></body></html>';
    }
    $queue = isset(self::QUEUES[$queue]) ? $queue : 'to_code';
    $html .= '<nav class="queues" aria-label="Werkvoorraad">';
    foreach (self::QUEUES as $key=>$label) $html .= '<a '.($queue === $key ? 'aria-current="page" ' : '').'href="'.$e($url('finance/betaalcentrum',['queue'=>$key])).'">'.$e($label).' ('.$data['counts'][$key].')</a>';
    $rows = array_values(array_filter($data['queues'][$queue], static fn(array $row): bool => $search === '' || stripos($row['invoice_number'].' '.$row['supplier_name'].' '.$row['project_label'], $search) !== false));
    $pages = max(1, (int)ceil(count($rows)/50));
    $page = min(max(1,$page),$pages);
    $html .= '</nav><section><h2>'.$e(self::QUEUES[$queue]).'</h2><form method="get" action="'.$payments.'">'.($project === null ? '' : '<input type="hidden" name="project_id" value="'.(int)$project['office_project_id'].'">').'<input type="hidden" name="queue" value="'.$e($queue).'"><label>Zoek factuur, leverancier of project <input name="q" maxlength="120" value="'.$e($search).'"></label><button>Zoeken</button></form>';
    if ($rows === []) $html .= '<p>Geen facturen in deze selectie. Kies een andere werkvoorraad of pas de zoekopdracht aan.</p>';
    else {
      $html .= '<div class="table"><table><thead><tr><th>Factuur / leverancier</th><th>Project</th><th>Vervaldatum</th><th>Inclusief btw</th><th>Controle</th></tr></thead><tbody>';
      foreach (array_slice($rows,($page-1)*50,50) as $row) $html .= '<tr><td><a href="'.$e($url('finance/factuur',['id'=>$row['invoice_id']])).'">'.$e($row['invoice_number']).'</a><br><small>'.$e($row['supplier_name']).'</small></td><td>'.$e($row['project_label']).'</td><td>'.self::date($row['due_date']).'<br><small>'.$e($row['priority']).'</small></td><td class="amount">'.self::money($row['amount_inc_vat']).'</td><td>' . (isset($row['line_count']) && (int)$row['line_count'] === 0 ? 'Controle niet mogelijk — factuurregels ontbreken' : $row['blocked_lines'].' blokkades · '.$row['unmatched_lines'].' ongematcht') . '</td></tr>';
      $html .= '</tbody></table></div><nav aria-label="Paginering">';
      if ($page>1) $html .= '<a href="'.$e($url('finance/betaalcentrum',['queue'=>$queue,'q'=>$search,'page'=>$page-1])).'">Vorige</a>';
      $html .= '<span>Pagina '.$page.' van '.$pages.'</span>';
      if ($page<$pages) $html .= '<a href="'.$e($url('finance/betaalcentrum',['queue'=>$queue,'q'=>$search,'page'=>$page+1])).'">Volgende</a>';
      $html .= '</nav>';
    }
    return $html . '<p>Een goedgekeurde vrijgave bewijst geen bankbetaling. Betaal-, vierogen- en reconciliatiecontroles blijven leidend.</p></section></main></div></body></html>';
  }

  private static function newInvoice(array $data): string {
    if (!OfficeMount::isTest() || !isset($data['upload_csrf'])) return '<p>Alleen beschikbaar in test.</p>';
    $action = self::e(OfficeMount::route('finance/nieuw'));
    $csrf = self::e($data['upload_csrf']);
    $html = '<section><h2>Inkoopfacturen toevoegen</h2><p>Maximaal 20 PDF-, JPG- of PNG-bestanden per keer, elk maximaal 10 MB; de serverlimiet kan lager zijn. Elk document wordt een privéconcept, niet automatisch geboekt.</p>';
    if(!empty($data['can_upload_drafts'])){
      $html .= '<form method="post" enctype="multipart/form-data" action="'.$action.'"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" id="finance-expected-count" name="expected_count" value=""><label>Documenten selecteren of hier slepen <input id="finance-upload-files" type="file" name="invoice_file[]" accept=".pdf,.jpg,.jpeg,.png" multiple required></label><button>Facturen uploaden</button></form>';
      $nonce=self::e($data['finance_script_nonce']??'');
      if($nonce!=='')$html.='<script nonce="'.$nonce.'">(function(){const f=document.getElementById("finance-upload-files"),n=document.getElementById("finance-expected-count");f.addEventListener("change",function(){n.value=String(f.files.length);f.setCustomValidity(f.files.length>20?"Selecteer maximaal 20 bestanden per keer.":"");});})();</script>';
    }
    if(!empty($data['upload_batch_results'])){
      $html.='<h3>Verwerkingsresultaat</h3><div class="table"><table><thead><tr><th>Bestand</th><th>Resultaat</th></tr></thead><tbody>';
      foreach($data['upload_batch_results'] as $row){
        $html.='<tr><td>'.self::e($row['name']).'</td><td>'.self::e($row['message']);
        if(isset($row['id']))$html.=' <a href="'.self::e(OfficeMount::route('finance/concept',['id'=>$row['id']])).'">Concept openen</a>';
        $html.='</td></tr>';
      }
      $html.='</tbody></table></div>';
    }
    $html.='</section>';
    if(array_key_exists('finance_mail_candidates',$data)&&!empty($data['can_upload_drafts'])){
      $html.='<section><h2>Toevoegen vanuit zakelijke e-mail</h2><p>Selecteer maximaal 20 factuurbijlagen. Alleen toegankelijke zakelijke mailboxen; documenten worden niet automatisch als factuur aangemerkt.</p>';
      if(empty($data['finance_mail_candidates']))$html.='<p>'.(!empty($data['finance_mail_unavailable'])?'Mailbron tijdelijk niet beschikbaar.':'Geen geschikte bijlagen beschikbaar.').'</p>';
      else{
        $html.='<form method="post" action="'.$action.'"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="import_mail"><div class="table"><table><thead><tr><th>Sel.</th><th>Bijlage</th><th>Onderwerp</th><th>Ontvangen</th></tr></thead><tbody>';
        foreach($data['finance_mail_candidates'] as $row)$html.='<tr><td><input type="checkbox" name="mail_attachment_ids[]" value="'.(int)$row['id'].'" aria-label="Bijlage selecteren"></td><td>'.self::e($row['filename']).'</td><td>'.self::e($row['subject']).'</td><td>'.self::e($row['received_at']).'</td></tr>';
        $html.='</tbody></table></div><button type="submit">Geselecteerde bijlagen toevoegen</button></form>';
      }
      $html.='</section>';
    }
    $html .= '<section><h2>Mijn conceptfacturen</h2><p>Privéconcepten. Uitlezen levert uitsluitend voorstellen op; boeking vereist afzonderlijke controle.</p>';
    if (empty($data['drafts'])) return $html . '<p>Geen concepten gevonden.</p></section>';
    $write=!empty($data['can_upload_drafts']);
    $queued=!empty($data['extraction_queue_enabled']);
    if($queued)$html.='<p>Wachtrij actief: maximaal 20 concepten per selectie. Vernieuw voor de actuele status. Mislukte of onderbroken pogingen worden niet automatisch herhaald.</p>';
    if($write)$html.='<form method="post" action="'.$action.'"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="extract_batch">';
    $html .= '<div class="table"><table><thead><tr>'.($write?'<th>Selectie</th>':'').'<th>Concept</th><th>Aangemaakt UTC</th><th>Type</th><th>Herkenning</th><th>Controle</th></tr></thead><tbody>';
    foreach ($data['drafts'] as $draft) {
      $link = self::e(OfficeMount::route('finance/concept', ['id'=>$draft['id']]));
      $extraction=match($draft['queue_state']??''){'queued'=>'In wachtrij','running'=>'Wordt uitgelezen','failed'=>'Mislukt; opnieuw selecteren','interrupted'=>'Onderbroken; opnieuw selecteren','denied'=>'Toegang of broncontrole geweigerd',default=>match($draft['extraction_status']??''){'extracted'=>'Uitgelezen','no_text'=>'Geen tekst',default=>'Nog niet uitgelezen'}};
      $html .= '<tr>'.($write?'<td><input type="checkbox" name="draft_ids[]" value="'.self::e($draft['id']).'" aria-label="Concept selecteren"></td>':'').'<td><a href="'.$link.'">'.self::e(($draft['original_name']??'')?:substr($draft['id'],0,12)).'</a></td><td>'.self::e($draft['created_at']).'</td><td>'.self::e($draft['mime']).'</td><td>'.self::e($extraction).'</td><td>'.self::e($draft['status']).'</td></tr>';
    }
    $html.='</tbody></table></div>';
    if($write)$html.='<button type="submit">'.($queued?'Geselecteerde concepten in wachtrij plaatsen (max. 20)':'Geselecteerde concepten uitlezen (max. 2)').'</button></form>';
    return $html.'</section>';
  }

  private static function draft(array $data): string {
    $draft = $data['draft'];
    $id = self::e($draft['id']);
    $mime = self::e($draft['mime']);
    $src = self::e(OfficeMount::route('finance/concept', ['id'=>$draft['id'], 'document'=>'1']));
    $status = ($draft['registered'] ?? false) === true ? 'Geregistreerd als inkoopconcept' : match($draft['status'] ?? '') {
      'manual_review_complete' => 'Controle compleet opgeslagen',
      'manual_review_incomplete' => 'Controle nog onvolledig',
      'uploaded_not_processed' => is_array($draft['extraction'] ?? null) ? 'Uitgelezen, nog controleren' : 'Nog uit te lezen',
      default => 'Concept — controleren',
    };
    $html = '<section><h2>Conceptfactuur '.$id.'</h2><p>Aangemaakt: '.self::e($draft['created_at']).' · '.$mime.'</p><p>Status: '.self::e($status).'</p>';
    $html .= '<p><a href="'.$src.'" target="_blank" rel="noopener noreferrer">Document openen</a></p>';
    if ($draft['mime'] === 'application/pdf') $html .= '<iframe title="Factuurdocument" src="'.$src.'" class="finance-document-frame"></iframe>';
    else $html .= '<img src="'.$src.'" alt="Geüpload factuurdocument" class="finance-document-image">';
    if(($draft['source_kind']??'')==='functional_mail_attachment')$html.='<p>Bron: zakelijke e-mailbijlage (origineel onveranderd).</p>';
    if (($draft['registered'] ?? false) === true) {
      $html .= '<p role="status">Dit origineel staat in het inkoopregister. Het privéconcept blijft als bron bewaard.</p>';
      if (isset($draft['registered_invoice_id'])) $html .= '<p><a href="'.self::e(OfficeMount::route('finance/dossier',['id'=>(int)$draft['registered_invoice_id']])).'">Naar geregistreerd inkoopconcept</a></p>';
      return $html.'</section>';
    }
    $provider=$draft['moneybird_recognition']??null;
    if(is_array($provider)){
      $state=$provider['state']??'';
      $html.='<h3>Moneybird-herkenning</h3><p role="status">'.self::e(match($state){
        'waiting'=>'Verzonden; wachten op herkenning en classificatie in Moneybird.',
        'recognized'=>'Bronbestand gecontroleerd; herkenningsvoorstel ontvangen. Handmatige controle vereist.',
        'submitting','reconciliation'=>'Aanlevering onzeker; eerst controleren, niet opnieuw versturen.',
        default=>'Providerstatus onbekend.',
      }).'</p>';
      if($state==='recognized'&&($provider['source_bytes_verified']??false)===true&&is_array($provider['proposal']??null)){
        $p=$provider['proposal'];
        $html.='<p>Leverancier: '.self::e($p['supplier_name']??'Onbekend').' · Referentie: '.self::e($p['reference']??'Onbekend').' · Datum: '.self::e($p['date']??'Onbekend').' · Vervaldatum: '.self::e($p['due_date']??'Onbekend').'</p>';
        $html.='<p>Netto: '.self::e($p['net']??'Onbekend').' · Bruto: '.self::e($p['gross']??'Onbekend').' '.self::e($p['currency']??'').'</p>';
        $html.='<div class="table"><table><thead><tr><th>Omschrijving</th><th>Aantal</th><th>Prijs</th><th>Netto</th><th>Btw %</th><th>Grootboek</th></tr></thead><tbody>';
        foreach($p['lines']??[] as $line){
          $html.='<tr>';
          foreach(['description','quantity','unit_price','net_amount','tax_percentage','ledger_name'] as $key)$html.='<td>'.self::e($line[$key]??'Onbekend').'</td>';
          $html.='</tr>';
        }
        $html.='</tbody></table></div><p>Dit is het providerresultaat, niet een boeking of goedkeuring. Ontbrekende waarden blijven onbekend.</p>';
      }
    }
    $extraction = $draft['extraction'] ?? null;
    $action = self::e(OfficeMount::route('finance/concept', ['id'=>$draft['id']]));
    $csrf = self::e($data['upload_csrf'] ?? '');
    $html .= '<h3>Automatische documentextractie</h3><p>Lees de factuur uit met de bestaande BREBO-service. Dit wijzigt geen handmatig ingevoerde gegevens en boekt niets.</p>';
    $html .= '<form method="post" action="'.$action.'"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="extract"><button type="submit">Factuur automatisch uitlezen</button></form>';
    if (($_GET['extracted'] ?? '') === '1') $html .= '<p role="status">Extractie opgeslagen. Controleer de brontekst met de PDF.</p>';
    if (is_array($extraction)) {
      $html .= '<details><summary>Uitgelezen brontekst · '.self::e($extraction['status'] ?? '').'</summary><pre class="finance-extracted-text">'.self::e($extraction['text'] ?? '').'</pre></details>';
    }
    $proposals = $draft['proposals'] ?? [];
    if ($proposals !== []) {
      $labels = ['supplier_name'=>'Leverancier','invoice_number'=>'Factuurnummer','invoice_date'=>'Factuurdatum','due_date'=>'Vervaldatum','amount_inc_vat'=>'Totaal inclusief btw','vat_amount'=>'Btw-bedrag'];
      $html .= '<h3>Herkenningsvoorstellen (niet gecontroleerd)</h3><p>Neem een waarde pas over nadat je deze met het originele document hebt vergeleken. Bestaande invoer wordt niet aangepast.</p><div class="table"><table><thead><tr><th>Veld</th><th>Voorstel</th><th>Controle</th></tr></thead><tbody>';
      foreach ($proposals as $key=>$proposal) {
        if (!isset($labels[$key])) continue;
        $html .= '<tr><td>'.self::e($labels[$key]).'</td><td>'.self::e($proposal['value'] ?? '').'</td><td>Handmatig controleren</td></tr>';
      }
      $html .= '</tbody></table></div>';
    }
    $lineCandidates = $draft['line_proposals'] ?? [];
    $html .= '<h3>Factuurregels herkennen (voorstellen)</h3>';
    if ($lineCandidates === []) {
      $html .= '<p>Geen betrouwbaar herkenbare factuurregels. Controleer de PDF; er zijn geen regels aangenomen.</p>';
    } else {
      $html .= '<p>Niet gecontroleerd of geboekt. Btw per regel is nog onbekend. Vergelijk elke regel met de originele factuur.</p>';
      $html .= '<div class="table"><table><thead><tr><th>Omschrijving</th><th>Aantal</th><th>Eenheid</th><th>Eenheidsprijs</th><th>Regeltotaal</th><th>Btw</th></tr></thead><tbody>';
      foreach ($lineCandidates as $candidate) {
        $html .= '<tr><td>'.self::e($candidate['description']).'</td><td>'.self::e($candidate['quantity']).'</td><td>'.self::e($candidate['unit']).'</td><td>'.self::e($candidate['unit_price']).'</td><td>'.self::e($candidate['line_total']).'</td><td>Nog controleren</td></tr>';
      }
      $html .= '</tbody></table></div>';
    }
    $duplicateCandidates = $draft['duplicate_candidates'] ?? [];
    $unverifiedCandidates = $draft['unverified_duplicate_candidates'] ?? [];
    if ($duplicateCandidates !== []) {
      $html .= '<p role="alert"><strong>Mogelijk dubbele conceptfactuur.</strong> Leverancier en factuurnummer komen overeen met een ander privéconcept. Controleer het document vóór verdere verwerking.</p><ul>';
      foreach ($duplicateCandidates as $otherId) {
        $link = self::e(OfficeMount::route('finance/concept', ['id'=>$otherId]));
        $html .= '<li><a href="'.$link.'">Vergelijk concept '.self::e(substr($otherId, 0, 12)).'</a></li>';
      }
      $html .= '</ul>';
    }
    if ($unverifiedCandidates !== []) {
      $html .= '<p role="alert"><strong>Leverancier nog verifiëren.</strong> Het factuurnummer komt overeen met een ander concept, maar bij minstens één concept ontbreekt de gecontroleerde leveranciersnaam.</p><ul>';
      foreach ($unverifiedCandidates as $otherId) {
        $link = self::e(OfficeMount::route('finance/concept', ['id'=>$otherId]));
        $html .= '<li><a href="'.$link.'">Controleer concept '.self::e(substr($otherId, 0, 12)).'</a></li>';
      }
      $html .= '</ul>';
    }
    if ($duplicateCandidates === [] && $unverifiedCandidates === []) {
      $html .= '<p>Conceptcontrole: geen mogelijke dubbele factuur gevonden binnen je eigen privéconcepten. Andere gebruikers vallen buiten deze controle.</p>';
    }
    $importedCandidates = $draft['imported_duplicate_candidates'] ?? [];
    if ($importedCandidates !== []) {
      $html .= '<p role="alert"><strong>Mogelijk dubbele Office-factuur.</strong> Hetzelfde factuurnummer bestaat in het toegankelijke Finance-register. Vergelijk leverancier, bedrag en document voordat je verdergaat.</p><ul>';
      foreach ($importedCandidates as $candidate) {
        $link = self::e(OfficeMount::route('finance/dossier', ['id'=>(int)$candidate['id']]));
        $html .= '<li><a href="'.$link.'">Factuur '.self::e($candidate['invoice_number']).'</a> · '.self::e($candidate['supplier_name']).' · '.self::e($candidate['status']).'</li>';
      }
      $html .= '</ul>';
    } else {
      $html .= '<p>Office-facturen: geen overeenkomstig factuurnummer binnen je toegankelijke Finance-register. Niet alle mogelijke bronnen zijn gecontroleerd.</p>';
    }
    $review = $draft['review'] ?? [];
    $action = self::e(OfficeMount::route('finance/concept', ['id'=>$draft['id']]));
    $csrf = self::e($data['upload_csrf'] ?? '');
    if (($_GET['saved'] ?? '') === '1') $html .= '<p role="status">Controlegegevens opgeslagen. Nog niet goedgekeurd.</p>';
    $html .= '<h3>Factuurgegevens controleren</h3><p>Herkenningsvoorstellen zijn alvast ingevuld waar nog geen opgeslagen waarde bestaat. Vergelijk alles met de originele factuur voordat je opslaat.</p>';
    $html .= '<form method="post" action="'.$action.'" class="finance-edit-grid"><input type="hidden" name="csrf" value="'.$csrf.'">';
    $fields = ['supplier_name'=>'Leverancier','invoice_number'=>'Factuurnummer','invoice_date'=>'Factuurdatum (DD-MM-JJJJ)','due_date'=>'Vervaldatum (DD-MM-JJJJ)','reference'=>'Referentie / project','amount_inc_vat'=>'Totaal inclusief btw','vat_amount'=>'Btw-bedrag'];
    foreach ($fields as $name=>$label) {
      $saved = trim((string)($review[$name] ?? ''));
      $suggested = trim((string)($proposals[$name]['value'] ?? ''));
      $displayValue = $saved !== '' ? $saved : $suggested;
      if (in_array($name, ['invoice_date','due_date'], true)
        && preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $displayValue)) {
        $displayValue = substr($displayValue, 8, 2) . '-' . substr($displayValue, 5, 2) . '-' . substr($displayValue, 0, 4);
      }
      $value = self::e($displayValue);
      $html .= '<label>'.self::e($label).'<input class="finance-full-input" name="'.$name.'" value="'.$value.'" maxlength="160"></label>';
    }
    $choices = $draft['project_choices'] ?? [];
    $selected = (int)($draft['office_project_id'] ?? 0);
    $html .= '<label class="finance-grid-full">BREBO Office-project (gecontroleerde koppeling)<select name="office_project_id" class="finance-full-input"><option value="">Nog niet gekoppeld</option>';
    foreach ($choices as $projectId=>$projectTitle) {
      $html .= '<option value="'.(int)$projectId.'"'.($selected === (int)$projectId ? ' selected' : '').'>'.self::e($projectTitle).' (#'.(int)$projectId.')</option>';
    }
    $html .= '</select></label>';
    if ($choices === []) $html .= '<p class="finance-grid-full">Geen geverifieerde projecten beschikbaar binnen je huidige toegangsrechten.</p>';
    $lines = is_array($draft['review_lines'] ?? null) && $draft['review_lines'] !== [] ? $draft['review_lines'] : ($draft['line_proposals'] ?? []);
    $lines = array_slice($lines, 0, 30);
    // Financial check uses saved lines only; extraction proposals are never approved implicitly.
    $savedLines = is_array($draft['review_lines'] ?? null) ? $draft['review_lines'] : [];
    $netCents = 0; $vatCents = 0; $complete = $savedLines !== [];
    foreach ($savedLines as $line) {
      $desc = trim((string)($line['description'] ?? ''));
      $qty = trim((string)($line['quantity'] ?? ''));
      $price = trim((string)($line['unit_price'] ?? ''));
      $total = trim((string)($line['line_total'] ?? ''));
      $rate = trim((string)($line['vat_rate'] ?? ''));
      if ($desc === '' || $qty === '' || $price === '' || $total === '' || $rate === '') { $complete = false; continue; }
      $q = (float)str_replace(',', '.', $qty);
      $p = (float)str_replace(',', '.', $price);
      $t = (int)round((float)str_replace(',', '.', $total) * 100);
      $v = (float)str_replace(',', '.', $rate);
      if (abs($q * $p * 100 - $t) > 1 || $v < 0 || $v > 100) $complete = false;
      $netCents += $t;
      $vatCents += (int)round($t * $v / 100);
    }
    $gross = trim((string)($review['amount_inc_vat'] ?? ''));
    $invoiceVat = trim((string)($review['vat_amount'] ?? ''));
    if ($gross === '' || $invoiceVat === '') $complete = false;
    $grossCents = (int)round((float)str_replace(',', '.', $gross) * 100);
    $invoiceVatCents = (int)round((float)str_replace(',', '.', $invoiceVat) * 100);
    $difference = $netCents + $vatCents - $grossCents;
    $vatDifference = $vatCents - $invoiceVatCents;
    $missing = [];
    if ($savedLines === []) $missing[] = 'Er zijn nog geen opgeslagen factuurregels';
    foreach ($savedLines as $i=>$line) {
      foreach (['description'=>'omschrijving','quantity'=>'aantal','unit_price'=>'prijs','line_total'=>'regeltotaal','vat_rate'=>'btw-percentage'] as $field=>$label) {
        if (trim((string)($line[$field] ?? '')) === '') $missing[] = 'Regel '.($i+1).': '.$label.' ontbreekt';
      }
    }
    if ($gross === '') $missing[] = 'Factuurtotaal inclusief btw ontbreekt';
    if ($invoiceVat === '') $missing[] = 'Btw-bedrag op factuur ontbreekt';
    $balanced = $complete && abs($difference) <= 1 && abs($vatDifference) <= 1;
    $html .= '<div class="finance-grid-full"><h3>Factuurtotalisatie (opgeslagen regels)</h3>';
    $html .= '<table class="finance-total-table"><tbody>';
    $html .= '<tr><th class="finance-align-left">Subtotaal exclusief btw</th><td class="finance-align-right">€ '.number_format($netCents / 100, 2, ',', '.').'</td></tr>';
    $vatByRate = [];
    foreach ($savedLines as $line) {
      $rateText = trim((string)($line['vat_rate'] ?? ''));
      $lineTotal = trim((string)($line['line_total'] ?? ''));
      if ($rateText === '' || $lineTotal === '') continue;
      $rate = (float)str_replace(',', '.', $rateText);
      $cents = (int)round((float)str_replace(',', '.', $lineTotal) * 100);
      $key = number_format($rate, 2, '.', '');
      $vatByRate[$key] = ($vatByRate[$key] ?? 0) + (int)round($cents * $rate / 100);
    }
    ksort($vatByRate, SORT_NUMERIC);
    foreach ($vatByRate as $rate=>$cents) {
      $html .= '<tr><th class="finance-align-left">Btw '.self::e(rtrim(rtrim(number_format((float)$rate, 2, ',', ''), '0'), ',')).'%</th><td class="finance-align-right">€ '.number_format($cents / 100, 2, ',', '.').'</td></tr>';
    }
    $html .= '<tr><th class="finance-align-left"><strong>Totaal inclusief btw</strong></th><td class="finance-align-right"><strong>€ '.number_format(($netCents + $vatCents) / 100, 2, ',', '.').'</strong></td></tr>';
    $html .= '</tbody></table>';
    $html .= '<p>Verschil met factuurtotaal: € '.number_format($difference / 100, 2, ',', '.').' · Verschil btw: € '.number_format($vatDifference / 100, 2, ',', '.').'</p>';
    if ($missing !== []) $html .= '<p role="alert"><strong>Ontbrekende gegevens:</strong> '.self::e(implode('; ', $missing)).'.</p>';
    $html .= $balanced ? '<p class="finance-positive"><strong>Bedragen sluiten aan.</strong> Nog niet goedgekeurd of geboekt.</p>' : '<p role="alert" class="finance-negative"><strong>Controle niet sluitend.</strong> Vul alle regelvelden en factuurbedragen in en controleer de verschillen. Nog niet goedgekeurd of geboekt.</p>';
    $html .= '</div>';
    $lineCount = min(30, max(5, count($lines) + 2));
    $html .= '<div class="finance-grid-full"><h3>Factuurregels controleren en opslaan</h3><p>Lege regels worden overgeslagen. Verwijder een regel door alle velden leeg te maken. Btw is een percentage per regel; geen boeking of goedkeuring.</p><input type="hidden" name="line_count" value="'.$lineCount.'"><div class="table"><table><thead><tr><th>Omschrijving</th><th>Aantal</th><th>Eenheid</th><th>Eenheidsprijs excl. btw</th><th>Btw %</th><th>Regeltotaal excl. btw</th></tr></thead><tbody>';
    for ($i = 0; $i < $lineCount; $i++) {
      $line = $lines[$i] ?? [];
      $html .= '<tr>';
      foreach (['description'=>180,'quantity'=>20,'unit'=>20,'unit_price'=>20,'vat_rate'=>20,'line_total'=>20] as $field=>$limit) {
        $html .= '<td><input aria-label="'.self::e($field.' regel '.($i+1)).'" name="line_'.$field.'['.$i.']" maxlength="'.$limit.'" class="finance-line-input" value="'.self::e($line[$field] ?? '').'"></td>';
      }
      $html .= '</tr>';
    }
    $html .= '</tbody></table></div></div>';
    $html .= '<div id="finance-live-check" role="status" aria-live="polite" class="finance-grid-full"><strong>Live berekening:</strong> vul aantal, prijs en btw per regel in.</div>';
    $html .= '<div class="finance-grid-full"><button type="submit">Controle opslaan</button></div></form>';
    $nonce = self::e($draft['script_nonce'] ?? '');
    if ($nonce !== '') $html .= '<script nonce="'.$nonce.'">(function(){
      const panel=document.getElementById("finance-live-check");
      const form=panel.closest("form");
      const rows=Array.from(form.querySelectorAll("input[name^=line_description]")).map(el=>el.closest("tr"));
      const money=n=>"€ "+(n/100).toLocaleString("nl-NL",{minimumFractionDigits:2,maximumFractionDigits:2});
      const parse=v=>{v=v.trim().replace(",",".");return /^[0-9]{1,9}(?:[.][0-9]{1,3})?$/.test(v)?Number(v):null;};
      function refresh(){
        let net=0,vat=0,missing=false,any=false;
        const vatRates=new Map();
        for(const row of rows){
          const get=k=>Array.from(row.querySelectorAll("input")).find(el=>el.name.startsWith("line_"+k+"["));
          const desc=get("description").value.trim(), q=parse(get("quantity").value),p=parse(get("unit_price").value),rate=parse(get("vat_rate").value);
          const total=get("line_total");
          if(!desc && !get("quantity").value && !get("unit_price").value && !get("vat_rate").value && !total.value)continue;
          any=true;
          if(!desc||q===null||p===null||rate===null||rate>100){missing=true;continue;}
          const cents=Math.round(q*p*100);
          const previous=total.dataset.previousCalculated;
          const current=parse(total.value);
          const currentCents=current===null?null:Math.round(current*100);
          const mayAutoFill=total.dataset.auto==="1" || total.value.trim()==="" || (previous!==undefined && currentCents===Number(previous));
          if(mayAutoFill){
            total.value=(cents/100).toFixed(2).replace(".",",");
            total.dataset.auto="1";
          }
          total.dataset.previousCalculated=String(cents);
          const entered=parse(total.value);
          if(entered===null || Math.abs(Math.round(entered*100)-cents)>1){missing=true;continue;}
          const lineCents=Math.round(entered*100);
          const tax=Math.round(lineCents*rate/100);
          net+=lineCents;vat+=tax;
          vatRates.set(rate,(vatRates.get(rate)||0)+tax);
        }
        const gross=parse(form.querySelector("[name=amount_inc_vat]").value);
        const declaredVat=parse(form.querySelector("[name=vat_amount]").value);
        const balanced=any&&!missing&&gross!==null&&declaredVat!==null&&Math.abs(net+vat-Math.round(gross*100))<=1&&Math.abs(vat-Math.round(declaredVat*100))<=1;
        const breakdown=Array.from(vatRates).sort((a,b)=>a[0]-b[0]).map(([rate,cents])=>"Btw "+rate+"%: "+money(cents)).join(" · ");
        panel.textContent="Live: subtotaal excl. btw "+money(net)+" · "+breakdown+" · Totaal incl. btw "+money(net+vat)+" — "+(balanced?"Bedragen sluiten aan (nog niet goedgekeurd).":"Nog niet sluitend of onvolledig. Sla op voor servercontrole.");
        panel.classList.toggle("finance-positive",balanced);panel.classList.toggle("finance-negative",!balanced);
      }
      for(const row of rows){
        const inputs=Array.from(row.querySelectorAll("input"));
        const field=k=>inputs.find(el=>el.name.startsWith("line_"+k+"["));
        const q=parse(field("quantity").value),p=parse(field("unit_price").value),total=field("line_total");
        if(q!==null&&p!==null){
          const oldCents=Math.round(q*p*100);
          total.dataset.previousCalculated=String(oldCents);
          const saved=parse(total.value);
          if(saved!==null&&Math.abs(Math.round(saved*100)-oldCents)<=1)total.dataset.auto="1";
        }
      }
      form.addEventListener("input",event=>{if(event.target.matches("[name^=line_total]"))event.target.dataset.auto="0";refresh();});
      refresh();
    })();</script>';

    if (($_GET['registration'] ?? '') === 'blocked') $html .= '<p role="alert">Registratie niet uitgevoerd. Controleer het origineel, de exacte bedragen en mogelijke dubbele registratie; open het concept opnieuw.</p>';
    if (isset($draft['review_token']) && ($draft['registration_available'] ?? false) === true) {
      $html .= '<h3>Inkoopconcept registreren</h3><p>De opgeslagen controle en het originele document worden één keer geregistreerd. Dit is geen goedkeuring of boeking; externe administratie wordt niet gewijzigd.</p>'
        .'<form method="post" action="'.$action.'"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="register_native"><input type="hidden" name="review_token" value="'.self::e($draft['review_token']).'">'
        .'<label><input type="checkbox" name="confirm_original_eur" value="1" required> Origineel en opgeslagen bedragen gecontroleerd; factuur luidt in EUR.</label> <button type="submit">Registreren als inkoopconcept</button></form>';
    } elseif (($draft['registration_available'] ?? false) === true) {
      $html .= '<p>Registreer pas nadat de opgeslagen controle compleet is en een toegankelijk project is gekoppeld.</p>';
    } else {
      $html .= '<p>Registratie nog niet beschikbaar.</p>';
    }
    return $html . '<p>Opslaan is geen goedkeuring. De dubbele-factuurcontrole betreft het native Office-register, niet alle externe bronnen.</p></section>';
  }

  private static function invoice(array $data): string {
    $e = self::e(...);
    $invoice = $data['invoice'];
    $hasLines = !empty($data['lines']);
    $html = '<section><h2>'.$e($invoice['invoice_number']).'</h2><p>'.$e($invoice['supplier_name']).' · '.self::money($invoice['amount_inc_vat']).' inclusief btw · Vervalt '.self::date($invoice['due_date']).'</p>';
    $html .= $hasLines ? '<p>'.$data['summary']['blocked_lines'].' geblokkeerde regels · '.$data['summary']['unmatched_lines'].' ongematchte regels</p>' : '<p class="notice" role="alert"><strong>Controle niet mogelijk — factuurregels ontbreken.</strong> De factuur is niet inhoudelijk gecontroleerd. Nul blokkades betekent hier niet dat de factuur akkoord is. Betaalvrijgave is niet toegestaan zonder de vereiste controles.</p>';
    if (isset($data['upload_csrf']) && OfficeMount::isTest()) {
      $action = self::e(OfficeMount::route('finance/factuur', ['id'=>(int)($invoice['id'] ?? $invoice['invoice_id'] ?? 0)]));
      $html .= '<section><h3>Factuurdocument toevoegen (test)</h3><p>PDF, JPG of PNG, maximaal 10 MB. Privé opgeslagen; geen automatische verwerking of verzending naar Moneybird.</p><form method="post" enctype="multipart/form-data" action="'.$action.'"><input type="hidden" name="csrf" value="'.$e($data['upload_csrf']).'"><label>Document <input type="file" name="invoice_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required></label><button type="submit">Document uploaden</button></form></section>';
      if (($_GET['uploaded'] ?? '') === '1') $html .= '<p role="status">Document veilig opgeslagen in de testomgeving. Nog niet verwerkt of doorgestuurd.</p>';
    }
    $status = ['pending_approval'=>'Ter goedkeuring','approved'=>'Goedgekeurd','rejected'=>'Afgewezen','cancelled'=>'Geannuleerd','executed'=>'Uitgevoerd'];
    $release = $data['payment_release']['status'] ?? '';
    $html .= '<p>Laatste betaalvrijgave: '.$e($status[$release] ?? ($release === '' ? 'Geen vrijgave' : 'Overige status')).'</p><p>G-rekeninginstructie: '.($data['g_account'] === null ? 'Geen instructie' : 'Aanwezig').'</p><details open><summary>Factuurregels en blokkades</summary><div class="table"><table><thead><tr><th>Regel</th><th>Omschrijving</th><th>Inclusief btw</th><th>Controle</th></tr></thead><tbody>';
    $reasons = ['missing_order'=>'Inkooporder ontbreekt','performance_table_missing'=>'Prestatiebron niet beschikbaar','invoice_line_missing'=>'Factuurregel ontbreekt','invoice_line_table_missing'=>'Factuurregelbron niet beschikbaar'];
    foreach ($data['lines'] as $line) {
      $blocked = $line['blocker']['blocked'] ?? false;
      $reason = $line['blocker']['reason'] ?? '';
      $text = $reasons[$reason] ?? ($blocked ? 'Prestatie, bewijs of matching controleren' : 'Geen regelblokkade');
      $html .= '<tr><td>'.$e($line['line_number']).'</td><td>'.$e($line['description'] ?? '').'</td><td class="amount">'.self::money($line['amount_inc_vat'] ?? 0).'</td><td>'.$e($text).'</td></tr>';
    }
    return $html . '</tbody></table></div></details><p>Wijzigingen en betalingen zijn hier nog niet beschikbaar.</p></section>';
  }
}

