<?php

namespace Drupal\superfund_blocks\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a Transcriptomics Overview Class chart block (Highcharts).
 *
 * Displays a Highcharts pie chart of how many distinct chemicals with
 * transcriptomic studies (superfund_transcriptomics) fall into each
 * chemical_class, joined from view_chemicals on Chemical_ID.
 *
 * @Block(
 *   id = "superfund_blocks_transcriptomics_overview_class_chart_highcharts",
 *   admin_label = @Translation("Transcriptomics Overview Class Chart (Highcharts)"),
 *   category = @Translation("Superfund Blocks"),
 * )
 */
class TranscriptomicsOverviewClassChartHighchartsBlock extends BlockBase implements BlockPluginInterface, ContainerFactoryPluginInterface {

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
    // 1. Count distinct transcriptomics chemicals per chemical class. Missing
    //    classes (no view_chemicals match, NULL, empty, or the literal string
    //    "NULL") are grouped as "Unclassified".
    // -------------------------------------------------------------------------
    $sql = "SELECT
        CASE
          WHEN vc.chemical_class IS NULL
            OR TRIM(vc.chemical_class) = ''
            OR UPPER(TRIM(vc.chemical_class)) = 'NULL'
          THEN 'Unclassified'
          ELSE vc.chemical_class
        END AS class,
        COUNT(DISTINCT st.Chemical_ID) AS count
      FROM superfund_transcriptomics st
      LEFT JOIN view_chemicals vc ON vc.Chemical_ID = st.Chemical_ID
      GROUP BY class
      ORDER BY count DESC";

    $rows = $this->database->query($sql)->fetchAll();

    if (empty($rows)) {
      return ['#markup' => ''];
    }

    $data = [];
    foreach ($rows as $row) {
      $data[] = [
        'name' => $row->class,
        'y'    => (int) $row->count,
      ];
    }

    $chart_id = 'chart-transcriptomics-overview-class-highcharts';

    // -------------------------------------------------------------------------
    // 2. Build the render array.
    //    - Highcharts CDN + exporting/export-data/accessibility modules loaded
    //      via html_head (no defer — causes race conditions).
    //    - Chart data passed through drupalSettings (the Drupal-safe way).
    //    - Chart init JS lives in an inline script that polls for readiness.
    // -------------------------------------------------------------------------
    $descriptor = "<div class='transcriptomics-overview-class-highcharts element-descriptor'>"
      . "The count of chemicals with transcriptomic studies per category. "
      . "PFAS = per- and polyfluoroalkyl substances, colloquially known as \"forever chemicals\". "
      . "PAH = polycyclic aromatic hydrocarbons, formed during incomplete burning. "
      . "PCB = polychlorinated biphenyls, a group of synthetic and toxic chlorinated hydrocarbon chemicals."
      . "</div>";

    $html = "<h2>Chemicals Studied</h2>"
      . "<div id='{$chart_id}' class='highcharts-light' style='width:100%;height:400px;'></div>"
      . $descriptor;

    // Inline init script — no defer, polls until Highcharts, drupalSettings,
    // and the chart container are all ready.
    $js = <<<JS
(function init() {
  if (typeof Highcharts === 'undefined' || typeof drupalSettings === 'undefined' || !document.getElementById('{$chart_id}')) {
    setTimeout(init, 50);
    return;
  }

  var chartDiv = document.getElementById('{$chart_id}');
  var settings = drupalSettings.superfundBlocks.transcriptomicsOverviewClassHighcharts['{$chart_id}'];

  var chartOptions = {
    chart: {
      type: 'pie',
    },
    title: { text: '' },
    subtitle: { text: '' },
    accessibility: {
      point: { valueSuffix: '%' },
    },
    tooltip: {
      pointFormat: '<b>{point.y}</b> ({point.percentage:.0f}%)',
    },
    legend: {
      enabled: true,
      align: 'center',
      verticalAlign: 'bottom',
      layout: 'horizontal',
      symbolRadius: 6,
    },
    exporting: {
      filename: 'transcriptomics-overview-class',
      csv: {
        columnHeaderFormatter: function (item, key) {
          return key === 'y' ? 'Count' : 'Chemical Class';
        },
      },
    },
    plotOptions: {
      pie: {
        allowPointSelect: true,
        cursor: 'pointer',
        showInLegend: true,
        dataLabels: [
          {
            enabled: true,
            distance: 20,
            format: '{point.name}',
          },
          {
            enabled: true,
            distance: -15,
            format: '{point.y}',
            style: { fontSize: '0.9em', textOutline: 'none' },
          },
        ],
      },
    },
    series: [
      {
        name: 'Chemicals',
        colorByPoint: true,
        data: settings.data,
      },
    ],
  };

  function renderChart() {
    Highcharts.chart(chartDiv, chartOptions);
  }

  if (chartDiv.offsetWidth !== 0) {
    renderChart();
  } else {
    var observer = new ResizeObserver(function (entries) {
      for (var entry of entries) {
        if (entry.contentRect.width !== 0) {
          observer.disconnect();
          renderChart();
          break;
        }
      }
    });
    observer.observe(chartDiv);
  }
})();
JS;

    return [
      '#type'     => 'markup',
      '#markup'   => $html,
      '#attached' => [
        // Pass chart data safely via drupalSettings — no inline JSON blobs.
        'drupalSettings' => [
          'superfundBlocks' => [
            'transcriptomicsOverviewClassHighcharts' => [
              $chart_id => [
                'data' => $data,
              ],
            ],
          ],
        ],
        'html_head' => [
          // Highcharts core — no defer so it's available before init runs.
          // Keys are shared with the other Highcharts blocks so the library
          // loads once per page.
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'script',
              '#attributes' => ['src' => 'https://code.highcharts.com/highcharts.js'],
            ],
            'highcharts_cdn',
          ],
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'script',
              '#attributes' => ['src' => 'https://code.highcharts.com/modules/exporting.js'],
            ],
            'highcharts_exporting_cdn',
          ],
          // export-data adds the "Download CSV/XLS" items to the export menu.
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'script',
              '#attributes' => ['src' => 'https://code.highcharts.com/modules/export-data.js'],
            ],
            'highcharts_export_data_cdn',
          ],
          [
            [
              '#type'       => 'html_tag',
              '#tag'        => 'script',
              '#attributes' => ['src' => 'https://code.highcharts.com/modules/accessibility.js'],
            ],
            'highcharts_accessibility_cdn',
          ],
          // Inline init script — no defer, polls for Highcharts readiness.
          [
            [
              '#type'  => 'html_tag',
              '#tag'   => 'script',
              '#value' => $js,
            ],
            'superfund_transcriptomics_overview_class_highcharts_init',
          ],
        ],
      ],
      '#cache' => [
        'contexts' => [],
      ],
    ];
  }

}
