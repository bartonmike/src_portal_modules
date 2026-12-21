<?php

namespace Drupal\superfund_blocks\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a Chemical Overview Table block.
 *
 * Lists every chemical that has sample or endpoint data (site-wide, not
 * scoped to a single chemical), with DataTables column-filter dropdowns for
 * Chemical Class and Endpoints.
 *
 * @Block(
 *   id = "superfund_blocks_chem_overview_table",
 *   admin_label = @Translation("Chemical Overview Table"),
 *   category = @Translation("Superfund Blocks"),
 * )
 */
class ChemOverviewTableBlock extends BlockBase implements BlockPluginInterface, ContainerFactoryPluginInterface {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    Connection $database,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->database = $database;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('database'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    // -------------------------------------------------------------------------
    // 1. Fetch every chemical with sample and/or endpoint data.
    // -------------------------------------------------------------------------
    $sql = "SELECT
        vc.Chemical_ID      AS chemical_id,
        vc.PREFERRED_NAME   AS chemical_name,
        vc.cas_number       AS cas_number,
        vc.chemical_class   AS chemical_class,
        vc.DTXSID           AS dtxsid,
        vc.PUBCHEM_CID      AS pubchem_cid,
        vc.INCHIKEY         AS inchikey,
        vc.IUPAC            AS iupac,
        vc.SMILES           AS smiles,
        vc.MOLECULAR_FORMULA AS molecular_formula,
        vc.Number_Rings     AS number_rings,
        vc.Chemical_Groups  AS chemical_groups,
        COALESCE(sc.sample_count, 0) AS sample_count,
        CONCAT_WS(',',
          CASE WHEN COALESCE(zf.zf_count, 0) > 0 THEN 'ZF' END,
          CASE WHEN COALESCE(sg.sg_count, 0) > 0 THEN 'SG' END
        ) AS data_flags
      FROM view_chemicals vc
      LEFT JOIN (
        SELECT vstc.Chemical_ID, COUNT(DISTINCT vstc.Sample_ID) AS sample_count
        FROM view_samplesToChemicals vstc
        GROUP BY vstc.Chemical_ID
      ) sc ON sc.Chemical_ID = vc.Chemical_ID
      LEFT JOIN (
        SELECT zcdr.Chemical_ID, COUNT(zcdr.Dose) AS zf_count
        FROM view_zebrafishChemDoseResponse zcdr
        WHERE zcdr.Dose > 0
        GROUP BY zcdr.Chemical_ID
      ) zf ON zf.Chemical_ID = vc.Chemical_ID
      LEFT JOIN (
        SELECT sgs.Chemical_ID, COUNT(*) AS sg_count
        FROM view_sigGeneStats sgs
        GROUP BY sgs.Chemical_ID
      ) sg ON sg.Chemical_ID = vc.Chemical_ID
      WHERE (
        COALESCE(sc.sample_count, 0) != 0
        OR CONCAT_WS(',',
             CASE WHEN COALESCE(zf.zf_count, 0) > 0 THEN 'ZF' END,
             CASE WHEN COALESCE(sg.sg_count, 0) > 0 THEN 'SG' END
           ) != ''
      )
      ORDER BY sample_count DESC";

    $rows = $this->database->query($sql)->fetchAll();

    if (empty($rows)) {
      return ['#markup' => ''];
    }

    // -------------------------------------------------------------------------
    // 2. Build the table.
    // -------------------------------------------------------------------------
    $esc = static fn($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    // Missing values (real NULL, empty, or the literal string "NULL" the
    // import stores) show as "Unknown" in the details panel.
    $detail_value = static function ($value) use ($esc): string {
      $value = trim((string) ($value ?? ''));
      return ($value === '' || strcasecmp($value, 'NULL') === 0) ? 'Unknown' : $esc($value);
    };

    $body_rows = [];
    foreach ($rows as $row) {
      // Collapsible "more details" panel under the chemical name. It's a
      // native <details>/<summary> (no JS needed, and allowed through
      // Drupal's markup filter). Its text is part of the cell, so the
      // table's search box matches these fields even while collapsed.
      $formula_html = $detail_value($row->molecular_formula);
      if ($formula_html !== 'Unknown') {
        $formula_html = preg_replace('/(\d+)/', '<sub>$1</sub>', $formula_html);
      }
      $details = [
        'DTXSID'            => $detail_value($row->dtxsid),
        'PubChem ID'        => $detail_value($row->pubchem_cid),
        'InChIKey'          => $detail_value($row->inchikey),
        'IUPAC'             => $detail_value($row->iupac),
        'SMILES'            => $detail_value($row->smiles),
        'Molecular Formula' => $formula_html,
        'Chemical Class'    => $detail_value($row->chemical_class),
        'Number of Rings'   => $detail_value($row->number_rings),
        'Chemical Groups'   => $detail_value($row->chemical_groups),
      ];
      $details_items = '';
      foreach ($details as $label => $value_html) {
        // Spaces between items keep the search text from running labels and
        // values together (e.g. "DTXSIDDTXSID7020182").
        $details_items .= "<dt>{$label}</dt> <dd>{$value_html}</dd> ";
      }
      $details_html = "<details class='chem-details'>"
        . "<summary><span class='chem-details-show'>Show more details</span><span class='chem-details-hide'>Hide details</span></summary>"
        . "<dl>{$details_items}</dl>"
        . '</details>';

      // Link by the human-readable CAS number when available, falling back
      // to the internal Chemical_ID for the rare chemical without one.
      $chemical_link_url = !empty($row->cas_number)
        ? '/chemicals/view?cas=' . rawurlencode($row->cas_number)
        : '/chemicals/view?id=' . rawurlencode($row->chemical_id ?? '');
      $chemical_name_esc  = htmlspecialchars($row->chemical_name ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $cas_number_esc     = htmlspecialchars($row->cas_number ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $chemical_class_esc = htmlspecialchars($row->chemical_class ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $sample_count_esc   = htmlspecialchars((string) ($row->sample_count ?? 0), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $endpoints_esc      = htmlspecialchars($row->data_flags ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

      $body_rows[] = "<tr>"
        // data-order keeps the column sorting by name alone, not the details text.
        . "<td data-order='{$chemical_name_esc}'><a href='{$chemical_link_url}'>{$chemical_name_esc}</a>{$details_html}</td>"
        . "<td>{$cas_number_esc}</td>"
        . "<td>{$chemical_class_esc}</td>"
        . "<td>{$sample_count_esc}</td>"
        . "<td>{$endpoints_esc}</td>"
        . '</tr>';
    }

    $rows_count      = count($rows);
    $body_rows_count = count($body_rows);

    $html = "<table id='chemicals_table' class='display'>"
      . '<thead>'
      . '<tr>'
      . '<th>Chemical Name</th>'
      . '<th>Cas Number</th>'
      . '<th>Chemical Class</th>'
      . '<th># Samples</th>'
      . '<th>Endpoints</th>'
      . '</tr>'
      . "<tr class='filters'><th></th><th></th><th></th><th></th><th></th></tr>"
      . '</thead>'
      . '<tbody>' . implode('', $body_rows) . '</tbody>'
      . '</table>';

    // -------------------------------------------------------------------------
    // 3. DataTables init — column-filter dropdowns for Chemical Class (col 2)
    //    and Endpoints (col 4). Polls for the DataTable library since it's
    //    expected to be loaded as a sitewide library rather than by this
    //    block.
    // -------------------------------------------------------------------------
    // Styling for the details panel. Goes in html_head since #markup is run
    // through Xss::filterAdmin(), which strips <style> tags.
    $css = '.chem-details{margin-top:4px;font-size:0.85em;}'
      . '.chem-details summary{cursor:pointer;color:#555;}'
      . '.chem-details .chem-details-hide{display:none;}'
      . '.chem-details[open] .chem-details-show{display:none;}'
      . '.chem-details[open] .chem-details-hide{display:inline;}'
      . '.chem-details dl{display:grid;grid-template-columns:max-content 1fr;gap:2px 12px;margin:6px 0 0;}'
      . '.chem-details dt{font-weight:bold;}'
      . '.chem-details dd{margin:0;overflow-wrap:anywhere;}';

    $js = <<<JS
(function init() {
  // Wait for the full document parse to finish, not just for the <table>
  // tag to exist — getElementById can return the table while the browser
  // is still mid-way through parsing/appending its ~1300 rows, and handing
  // a partially-built tbody to DataTables is what was causing rows to look
  // randomly truncated (fewer <td>s than expected) on some loads.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
    return;
  }

  if (typeof DataTable === 'undefined' || !document.getElementById('chemicals_table')) {
    setTimeout(init, 50);
    return;
  }

  // Debug aid: PHP-side counts (what this request's query/render produced)
  // vs. the actual DOM row count at the moment DataTables is about to take
  // over — a mismatch here would point at caching/rendering between PHP
  // and the browser rather than the query itself.
  // console.log(
  //   '[ChemOverviewTable] SQL rows:', {$rows_count},
  //   'body_rows built:', {$body_rows_count},
  //   'DOM tbody rows:', document.querySelectorAll('#chemicals_table tbody tr').length
  // );

  new DataTable('#chemicals_table', {
    pageLength: 20,
    orderCellsTop: true,
    initComplete: function () {
      var api = this.api();

      // ---- Punctuation-agnostic global search --------------------------
      // Strips punctuation/dashes/spaces/brackets/parens from both the
      // typed search value and each row's text, then requires every
      // resulting piece to appear somewhere in the row (AND, not OR) — so
      // "50-00-0", "50 00 0", and "500 0" all find the same CAS number.
      var searchTokens = [];

      function stripHtml(v) {
        if (v == null) {
          return '';
        }
        var tmp = document.createElement('div');
        tmp.innerHTML = String(v);
        return (tmp.textContent || tmp.innerText || '').trim();
      }

      function tokenize(str) {
        // \x26/\x3c/\x3e (&, <, >) instead of the literal characters —
        // this site's rendering pipeline HTML-entity-encodes bare &, <, >
        // inside inline <script> content, which would otherwise turn this
        // into a character class containing stray a/m/p/l/t/g letters.
        var normalized = String(str)
          .toLowerCase()
          .replace(/[.,\/#!$%\^*;:{}=\-_`~()\[\]'"?]/g, ' ')
          .replace(/\s+/g, ' ')
          .trim();
        return normalized === '' ? [] : normalized.split(' ');
      }

      DataTable.ext.search.push(function (settings, data) {
        if (settings.nTable.id !== 'chemicals_table' || !searchTokens.length) {
          return true;
        }
        var haystack = tokenize(data.map(stripHtml).join(' ')).join(' ');
        return searchTokens.every(function (token) {
          return haystack.indexOf(token) !== -1;
        });
      });

      var searchInput = document.querySelector('#chemicals_table_wrapper input[type="search"]');
      if (searchInput) {
        // Replace the input to drop DataTables' own keyup listener — we
        // want our tokenized matching to be the only thing filtering,
        // not stacked on top of the default substring search.
        var freshInput = searchInput.cloneNode(true);
        searchInput.parentNode.replaceChild(freshInput, searchInput);

        var termsDisplay = document.createElement('div');
        termsDisplay.className = 'search-terms-display';
        termsDisplay.style.cssText = 'margin-top:4px;font-size:0.85em;color:#555;';
        freshInput.closest('div').insertAdjacentElement('afterend', termsDisplay);

        freshInput.addEventListener('input', function () {
          searchTokens = tokenize(this.value);
          termsDisplay.textContent = searchTokens.length
            ? 'Searching for: ' + searchTokens.join(', ')
            : '';
          api.draw();
        });
      }

      // Filters needed: Chemical Class (col 2), Endpoints (col 4).
      // No filters for Chemical Name, CAS, Sample Count.
      var filterCols = [2, 4];

      filterCols.forEach(function (colIdx) {
        var column = api.column(colIdx);

        var cell = document.querySelector(
          '#chemicals_table thead tr.filters th:nth-child(' + (colIdx + 1) + ')'
        );
        cell.replaceChildren();

        var select = document.createElement('select');
        select.add(new Option(''));
        select.style.width = '100%';
        cell.appendChild(select);

        // Stable id so other blocks on the page (e.g. the chemical class
        // pie chart) can drive this filter from outside this script.
        if (colIdx === 2) {
          select.id = 'chemicals-table-class-filter';
        }

        select.addEventListener('change', function () {
          column.search(this.value, { exact: true }).draw();
        });

        column
          .data()
          .unique()
          .sort()
          .each(function (d) {
            var tmp = document.createElement('div');
            tmp.innerHTML = d;
            var text = tmp.textContent || tmp.innerText || '';
            select.add(new Option(text, text));
          });
      });

      // Exposed so the chemical class pie chart (a separate block) can
      // filter this table when a slice is clicked, without either block
      // needing to know the other's internals beyond this one function.
      window.superfundBlocks = window.superfundBlocks || {};
      window.superfundBlocks.filterChemicalsTableByClass = function (className) {
        var select = document.getElementById('chemicals-table-class-filter');
        if (!select) {
          return;
        }
        // The table leaves an unclassified chemical's class cell blank
        // rather than labeling it, unlike the chart's "Unclassified" slice.
        select.value = className === 'Unclassified' ? '' : className;
        select.dispatchEvent(new Event('change'));
        document.getElementById('chemicals_table').scrollIntoView({ behavior: 'smooth', block: 'start' });
      };
    },
  });
})();
JS;

    return [
      '#type'     => 'markup',
      '#markup'   => $html,
      '#attached' => [
        'html_head' => [
          // jQuery + DataTables — not loaded sitewide, so this block brings
          // its own copies.
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'script',
              '#attributes' => ['src' => 'https://code.jquery.com/jquery-3.7.1.js'],
            ],
            'jquery_cdn_chem_overview_table',
          ],
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'link',
              '#attributes' => [
                'rel'  => 'stylesheet',
                'href' => 'https://cdn.datatables.net/2.3.2/css/dataTables.dataTables.css',
              ],
            ],
            'datatables_css_cdn_chem_overview_table',
          ],
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'script',
              '#attributes' => ['src' => 'https://cdn.datatables.net/2.3.2/js/dataTables.js'],
            ],
            'datatables_js_cdn_chem_overview_table',
          ],
          [
            [
              '#type'  => 'html_tag',
              '#tag'   => 'style',
              '#value' => $css,
            ],
            'superfund_chem_overview_table_style',
          ],
          [
            [
              '#type'  => 'html_tag',
              '#tag'   => 'script',
              '#value' => $js,
            ],
            'superfund_chem_overview_table_init',
          ],
        ],
      ],
      '#cache' => [
        'contexts' => [],
      ],
    ];
  }

}
