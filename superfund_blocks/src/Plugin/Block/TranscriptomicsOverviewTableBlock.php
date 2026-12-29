<?php

namespace Drupal\superfund_blocks\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a Transcriptomics Overview Table block.
 *
 * Lists every transcriptomic study (row of superfund_transcriptomics) with
 * its comparison id, chemical, CAS number, concentration, timepoint, model
 * system, and GEO accession (linked to its NCBI GEO page), in a DataTable
 * with column-filter dropdowns for Timepoint and Model System.
 *
 * @Block(
 *   id = "superfund_blocks_transcriptomics_overview_table",
 *   admin_label = @Translation("Transcriptomics Overview Table"),
 *   category = @Translation("Superfund Blocks"),
 * )
 */
class TranscriptomicsOverviewTableBlock extends BlockBase implements BlockPluginInterface, ContainerFactoryPluginInterface {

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
   * Returns the trimmed value, or NULL when it's missing: a real NULL, empty,
   * or the literal string "NULL".
   */
  protected function valueOf($value): ?string {
    $value = trim((string) ($value ?? ''));
    return ($value === '' || strcasecmp($value, 'NULL') === 0) ? NULL : $value;
  }

  /**
   * HTML-escapes a value.
   */
  protected function esc(?string $value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    // -------------------------------------------------------------------------
    // 1. Fetch every transcriptomic study.
    // -------------------------------------------------------------------------
    $sql = "SELECT
        st.Comparison_ID  AS comparison_id,
        st.Chemical_ID    AS chemical_id,
        st.Chemical_Name  AS chemical_name,
        st.CAS_Number     AS cas_number,
        st.Concentration  AS concentration,
        st.Timepoint      AS timepoint,
        st.Model_System   AS model_system,
        st.GEO_Accession  AS geo_accession
      FROM superfund_transcriptomics st
      ORDER BY st.Comparison_ID";

    $rows = $this->database->query($sql)->fetchAll();

    if (empty($rows)) {
      return ['#markup' => ''];
    }

    // -------------------------------------------------------------------------
    // 2. Build the table.
    // -------------------------------------------------------------------------
    $body_rows = [];
    foreach ($rows as $row) {
      $chemical_name = $this->valueOf($row->chemical_name);
      $cas_number    = $this->valueOf($row->cas_number);
      $chemical_id   = $this->valueOf($row->chemical_id);
      $geo_accession = $this->valueOf($row->geo_accession);
      $model_system  = $this->valueOf($row->model_system);

      // Placeholder CAS numbers (e.g. 3421_NO_CAS) mean there's no real CAS.
      $has_real_cas = $cas_number !== NULL && !preg_match('/_NO_CAS$/i', $cas_number);

      // Chemical name links to its chemical page by Chemical_ID.
      $chemical_name_html = $this->esc($chemical_name ?? 'Unknown');
      if ($chemical_name !== NULL && $chemical_id !== NULL) {
        $chemical_name_html = "<a href='/chemicals/view?id=" . rawurlencode($chemical_id) . "'>{$chemical_name_html}</a>";
      }

      $geo_html = 'Unknown';
      if ($geo_accession !== NULL) {
        $geo_html = "<a target='_blank' rel='noopener' href='https://www.ncbi.nlm.nih.gov/geo/query/acc.cgi?acc="
          . rawurlencode($geo_accession) . "'>" . $this->esc($geo_accession) . '</a>';
      }

      $body_rows[] = '<tr>'
        . '<td>' . $this->esc($this->valueOf($row->comparison_id) ?? '') . '</td>'
        . "<td data-order='" . $this->esc($chemical_name ?? '') . "'>{$chemical_name_html}</td>"
        . '<td>' . ($has_real_cas ? $this->esc($cas_number) : 'Unknown') . '</td>'
        . '<td>' . $this->esc($this->valueOf($row->concentration) ?? 'Unknown') . '</td>'
        . '<td>' . $this->esc($this->valueOf($row->timepoint) ?? 'Unknown') . '</td>'
        . '<td>' . $this->esc($model_system !== NULL ? ucfirst($model_system) : 'Unknown') . '</td>'
        . "<td>{$geo_html}</td>"
        . '</tr>';
    }

    $html = "<h2>All Studies</h2>"
      . "<table id='transcriptomics_table' class='display'>"
      . '<thead>'
      . '<tr>'
      . '<th>Comparison ID</th>'
      . '<th>Chemical Name</th>'
      . '<th>CAS Number</th>'
      . '<th>Concentration</th>'
      . '<th>Timepoint</th>'
      . '<th>Model System</th>'
      . '<th>GEO Accession</th>'
      . '</tr>'
      . '</thead>'
      . '<tbody>' . implode('', $body_rows) . '</tbody>'
      . '</table>';

    // -------------------------------------------------------------------------
    // 3. Filter panel styling. Goes in html_head since #markup is run through
    //    Xss::filterAdmin(), which strips <style> tags.
    // -------------------------------------------------------------------------
    $css = '.transcriptomics-filters{background:#f7f7f7;border:1px solid #ddd;border-radius:6px;padding:12px 14px;margin-bottom:16px;}'
      . '.transcriptomics-filters-row{display:flex;flex-wrap:wrap;gap:12px;}'
      . '.transcriptomics-filter{display:flex;flex-direction:column;min-width:120px;}'
      . '.transcriptomics-filter-wide{min-width:300px;}'
      . '.transcriptomics-filter label{font-weight:bold;font-size:0.85em;margin-bottom:4px;}'
      . '.transcriptomics-filter select{padding:4px 6px;}'
      . '.transcriptomics-clear-filters{margin-top:10px;background:#d83f0b;color:#fff;border:0;border-radius:4px;padding:6px 14px;cursor:pointer;}'
      . '.transcriptomics-clear-filters:hover{background:#b53309;}';

    // -------------------------------------------------------------------------
    // 4. DataTables init + a dropdown filter panel above the table, one
    //    dropdown per column (except Comparison ID). The panel is built in JS
    //    because Drupal's markup filter strips <select>/<label>/<button>.
    // -------------------------------------------------------------------------
    $js = <<<JS
(function init() {
  // Wait for the full document parse so DataTables never gets a
  // partially-built tbody.
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
    return;
  }

  if (typeof DataTable === 'undefined' || !document.getElementById('transcriptomics_table')) {
    setTimeout(init, 50);
    return;
  }

  // Column index -> filter label. Chemical Name gets a wider dropdown.
  var filters = [
    { col: 1, label: 'Chemical Name', wide: true },
    { col: 2, label: 'CAS Number' },
    { col: 3, label: 'Concentration' },
    { col: 4, label: 'Timepoint' },
    { col: 5, label: 'Model System' },
    { col: 6, label: 'GEO Accession' },
  ];

  function cellText(html) {
    var tmp = document.createElement('div');
    tmp.innerHTML = html;
    return (tmp.textContent || tmp.innerText || '').trim();
  }

  // Escapes regex special characters so values match literally. Uses a
  // replacer function rather than '\$&' — this site's rendering pipeline
  // HTML-entity-encodes bare ampersands inside inline <script> content.
  function escapeRegex(text) {
    return text.replace(/[.*+?^\${}()|[\]\\\\]/g, function (c) {
      return '\\\\' + c;
    });
  }

  new DataTable('#transcriptomics_table', {
    pageLength: 20,
    initComplete: function () {
      var api = this.api();
      var wrapper = document.getElementById('transcriptomics_table_wrapper');

      var panel = document.createElement('div');
      panel.className = 'transcriptomics-filters';
      var row = document.createElement('div');
      row.className = 'transcriptomics-filters-row';
      panel.appendChild(row);

      var selects = [];

      filters.forEach(function (f) {
        var column = api.column(f.col);

        var group = document.createElement('div');
        group.className = 'transcriptomics-filter' + (f.wide ? ' transcriptomics-filter-wide' : '');

        var selectId = 'transcriptomics-filter-' + f.col;
        var label = document.createElement('label');
        label.htmlFor = selectId;
        label.textContent = f.label;

        var select = document.createElement('select');
        select.id = selectId;
        select.add(new Option('All', ''));

        // Unique cell text for this column, sorted naturally so numbers
        // order correctly (e.g. "2 uM" before "10 uM").
        var seen = {};
        var values = [];
        column.data().each(function (d) {
          var text = cellText(d);
          // Nested ifs rather than a double ampersand (see escapeRegex).
          if (text !== '') {
            if (!seen[text]) {
              seen[text] = true;
              values.push(text);
            }
          }
        });
        values.sort(function (a, b) {
          return a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
        });
        values.forEach(function (text) {
          select.add(new Option(text, text));
        });

        // Exact match on the cell's text; "All" clears this column's filter.
        select.addEventListener('change', function () {
          var value = this.value;
          column.search(value === '' ? '' : '^' + escapeRegex(value) + '$', { regex: true, smart: false }).draw();
        });

        group.appendChild(label);
        group.appendChild(select);
        row.appendChild(group);
        selects.push(select);
      });

      var clearButton = document.createElement('button');
      clearButton.type = 'button';
      clearButton.className = 'transcriptomics-clear-filters';
      clearButton.textContent = 'Clear Filters';
      clearButton.addEventListener('click', function () {
        selects.forEach(function (select) {
          select.value = '';
        });
        api.columns().search('');
        api.draw();
      });
      panel.appendChild(clearButton);

      wrapper.parentNode.insertBefore(panel, wrapper);

      // Exposed so the Studies by Species bar chart (a separate block) can
      // filter this table when a bar is clicked. A bar is a base species
      // (e.g. "D. rerio") covering its variants ("D. rerio - WFIKKN1
      // Mutant"), so this matches the species with or without a " - ..."
      // suffix. The Model System dropdown is set to "All" since the filter
      // can span several of its values.
      window.superfundBlocks = window.superfundBlocks || {};
      window.superfundBlocks.filterTranscriptomicsTableBySpecies = function (species) {
        var modelSystemSelect = document.getElementById('transcriptomics-filter-5');
        if (modelSystemSelect) {
          modelSystemSelect.value = '';
        }
        api.column(5)
          .search('^' + escapeRegex(species) + '( - .*)?$', { regex: true, smart: false, caseInsensitive: true })
          .draw();
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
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
            'jquery_cdn_transcriptomics_overview_table',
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
            'datatables_css_cdn_transcriptomics_overview_table',
          ],
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'script',
              '#attributes' => ['src' => 'https://cdn.datatables.net/2.3.2/js/dataTables.js'],
            ],
            'datatables_js_cdn_transcriptomics_overview_table',
          ],
          [
            [
              '#type'  => 'html_tag',
              '#tag'   => 'style',
              '#value' => $css,
            ],
            'superfund_transcriptomics_overview_table_style',
          ],
          [
            [
              '#type'  => 'html_tag',
              '#tag'   => 'script',
              '#value' => $js,
            ],
            'superfund_transcriptomics_overview_table_init',
          ],
        ],
      ],
      '#cache' => [
        'contexts' => [],
      ],
    ];
  }

}
