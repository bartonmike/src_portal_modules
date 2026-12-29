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
 * its comparison id, chemical, CAS number, chemical class (from
 * view_chemicals, joined on Chemical_ID), concentration, timepoint, model
 * system, and GEO accession (linked to its NCBI GEO page), in a DataTable
 * with in-column dropdown filters for Chemical Class and Model System.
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
    // 1. Fetch every transcriptomic study, with its chemical class from
    //    view_chemicals.
    // -------------------------------------------------------------------------
    $sql = "SELECT
        st.Comparison_ID  AS comparison_id,
        st.Chemical_ID    AS chemical_id,
        st.Chemical_Name  AS chemical_name,
        st.CAS_Number     AS cas_number,
        vc.chemical_class AS chemical_class,
        st.Concentration  AS concentration,
        st.Timepoint      AS timepoint,
        st.Model_System   AS model_system,
        st.GEO_Accession  AS geo_accession
      FROM superfund_transcriptomics st
      LEFT JOIN view_chemicals vc ON vc.Chemical_ID = st.Chemical_ID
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

      // Missing classes are labeled "Unclassified", matching the pie chart.
      $chemical_class = $this->valueOf($row->chemical_class) ?? 'Unclassified';

      $body_rows[] = '<tr>'
        . '<td>' . $this->esc($this->valueOf($row->comparison_id) ?? '') . '</td>'
        . "<td data-order='" . $this->esc($chemical_name ?? '') . "'>{$chemical_name_html}</td>"
        . '<td>' . ($has_real_cas ? $this->esc($cas_number) : 'Unknown') . '</td>'
        . '<td>' . $this->esc($chemical_class) . '</td>'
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
      . '<th>Chemical Class</th>'
      . '<th>Concentration</th>'
      . '<th>Timepoint</th>'
      . '<th>Model System</th>'
      . '<th>GEO Accession</th>'
      . '</tr>'
      . "<tr class='filters'><th></th><th></th><th></th><th></th><th></th><th></th><th></th><th></th></tr>"
      . '</thead>'
      . '<tbody>' . implode('', $body_rows) . '</tbody>'
      . '</table>';

    // -------------------------------------------------------------------------
    // 3. DataTables init — in-column dropdown filters for Chemical Class
    //    (col 3) and Model System (col 6), same pattern as the chemical
    //    overview table.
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

  var CLASS_COL        = 3;
  var MODEL_SYSTEM_COL = 6;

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
    orderCellsTop: true,
    initComplete: function () {
      var api = this.api();

      [CLASS_COL, MODEL_SYSTEM_COL].forEach(function (colIdx) {
        var column = api.column(colIdx);

        var cell = document.querySelector(
          '#transcriptomics_table thead tr.filters th:nth-child(' + (colIdx + 1) + ')'
        );
        cell.replaceChildren();

        var select = document.createElement('select');
        select.id = 'transcriptomics-table-filter-' + colIdx;
        select.add(new Option(''));
        select.style.width = '100%';
        cell.appendChild(select);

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

      // Exposed so the Studies by Species bar chart (a separate block) can
      // filter this table when a bar is clicked. A bar is a base species
      // (e.g. "D. rerio") covering its variants ("D. rerio - WFIKKN1
      // Mutant"), so this matches the species with or without a " - ..."
      // suffix. The Model System dropdown is reset to blank since the filter
      // can span several of its values.
      window.superfundBlocks = window.superfundBlocks || {};
      window.superfundBlocks.filterTranscriptomicsTableBySpecies = function (species) {
        var select = document.getElementById('transcriptomics-table-filter-' + MODEL_SYSTEM_COL);
        if (select) {
          select.value = '';
        }
        api.column(MODEL_SYSTEM_COL)
          .search('^' + escapeRegex(species) + '( - .*)?$', { regex: true, smart: false, caseInsensitive: true })
          .draw();
        document.getElementById('transcriptomics_table').scrollIntoView({ behavior: 'smooth', block: 'start' });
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
