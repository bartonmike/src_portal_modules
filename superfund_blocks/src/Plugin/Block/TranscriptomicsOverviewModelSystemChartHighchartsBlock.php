<?php

namespace Drupal\superfund_blocks\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a Transcriptomics Overview Model System chart block (Highcharts).
 *
 * Displays a Highcharts bar chart of how many transcriptomic studies exist
 * per Model_System (e.g. zebrafish, human). Each row of
 * superfund_transcriptomics is one study.
 *
 * @Block(
 *   id = "superfund_blocks_transcriptomics_overview_model_system_chart_highcharts",
 *   admin_label = @Translation("Transcriptomics Overview Model System Chart (Highcharts)"),
 *   category = @Translation("Superfund Blocks"),
 * )
 */
class TranscriptomicsOverviewModelSystemChartHighchartsBlock extends BlockBase implements BlockPluginInterface, ContainerFactoryPluginInterface {

  /**
   * Bar color — matches the blue used by the other overview bar charts
   * (rgb(31, 119, 180)).
   */
  protected const BAR_COLOR = '#1f77b4';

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
    // 1. Count studies (one per row) per model system.
    // -------------------------------------------------------------------------
    $sql = "SELECT
        st.Model_System AS model_system,
        COUNT(*) AS count
      FROM superfund_transcriptomics st
      WHERE st.Model_System IS NOT NULL
        AND TRIM(st.Model_System) != ''
        AND UPPER(TRIM(st.Model_System)) != 'NULL'
      GROUP BY st.Model_System
      ORDER BY count DESC";

    $rows = $this->database->query($sql)->fetchAll();

    if (empty($rows)) {
      return ['#markup' => ''];
    }

    $categories = [];
    $values     = [];
    foreach ($rows as $row) {
      // Capitalize the first letter for display (e.g. "zebrafish" -> "Zebrafish").
      $categories[] = ucfirst((string) $row->model_system);
      $values[]     = (int) $row->count;
    }

    $chart_id = 'chart-transcriptomics-overview-model-system-highcharts';

    // -------------------------------------------------------------------------
    // 2. Build the render array.
    //    - Highcharts CDN + exporting/export-data/accessibility modules loaded
    //      via html_head (no defer — causes race conditions).
    //    - Chart data passed through drupalSettings (the Drupal-safe way).
    //    - Chart init JS lives in an inline script that polls for readiness.
    // -------------------------------------------------------------------------
    $descriptor = "<div class='transcriptomics-overview-model-system-highcharts element-descriptor'>"
      . "<strong>Transcriptomic Studies:</strong> The number of transcriptomic studies "
      . "(chemical exposure comparisons) performed in each model system."
      . "</div>";

    $html = "<h2>Transcriptomic Studies</h2>"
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
  var settings = drupalSettings.superfundBlocks.transcriptomicsOverviewModelSystemHighcharts['{$chart_id}'];

  var chartOptions = {
    chart: {
      type: 'bar',
    },
    title: { text: '' },
    subtitle: { text: '' },
    xAxis: {
      categories: settings.categories,
      title: { text: null },
    },
    yAxis: {
      min: 0,
      allowDecimals: false,
      title: { text: 'Number of Studies' },
    },
    tooltip: {
      pointFormat: '<b>{point.y}</b> studies',
    },
    legend: {
      enabled: false,
    },
    exporting: {
      filename: 'transcriptomics-overview-model-system',
      csv: {
        columnHeaderFormatter: function (item, key) {
          return key === 'y' ? 'Number of Studies' : 'Model System';
        },
      },
    },
    plotOptions: {
      bar: {
        color: settings.color,
        dataLabels: {
          enabled: true,
        },
      },
      series: {
        showInLegend: false,
      },
    },
    series: [
      {
        name: 'Studies',
        data: settings.values,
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
            'transcriptomicsOverviewModelSystemHighcharts' => [
              $chart_id => [
                'categories' => $categories,
                'values'     => $values,
                'color'      => self::BAR_COLOR,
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
            'superfund_transcriptomics_overview_model_system_highcharts_init',
          ],
        ],
      ],
      '#cache' => [
        'contexts' => [],
      ],
    ];
  }

}
