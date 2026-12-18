<?php

namespace Drupal\superfund_blocks\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Markup;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides an Environmental Sample Zebrafish BMD Endpoint Selector Table block.
 *
 * Lists zebrafish endpoints for a sample (grouped into Morphological and
 * Behavioral) with AUC/BMD10/BMD50 summary bars. Clicking an endpoint that
 * has data calls into the companion EnvSampZfBmdRespChartBlock's exposed
 * render function — window.superfundBlocks.envSampZfBmdResp['<chart_id>'] —
 * to switch which endpoint's concentration-response curve is displayed,
 * without a page reload. Both blocks derive the same chart_id from the
 * sample id, so they only need to be placed on the same sample page.
 *
 * @Block(
 *   id = "superfund_blocks_env_samp_zf_bmd_selector_table",
 *   admin_label = @Translation("Environmental Sample Zebrafish BMD Endpoint Selector Table"),
 *   category = @Translation("Superfund Blocks"),
 * )
 */
class EnvSampZfBmdSelectorTableBlock extends BlockBase implements BlockPluginInterface, ContainerFactoryPluginInterface {

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected RequestStack $requestStack;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    Connection $database,
    RequestStack $request_stack,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->database = $database;
    $this->requestStack = $request_stack;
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
      $container->get('request_stack'),
    );
  }

  /**
   * Builds the superscript reference-link markup for an endpoint.
   *
   * @param string|null $endpoint_link
   *   Pipe-separated ("|") list of reference URLs, or NULL/'NA'.
   */
  protected function endpointLinksHtml(?string $endpoint_link): string {
    if (empty($endpoint_link) || strtoupper(trim($endpoint_link)) === 'NA') {
      return '';
    }

    $links = preg_split('/\s*\|\s*/', trim($endpoint_link));
    $sup_links = [];

    foreach ($links as $index => $link) {
      $link = trim($link);
      if ($link === '' || strtoupper($link) === 'NA') {
        continue;
      }
      $safe_link = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $sup_links[] = '<sup class="endpoint-link-ref"><a target="_blank" rel="noopener noreferrer" href="' . $safe_link . '">[' . $index . ']</a></sup>';
    }

    return implode('', $sup_links);
  }

  /**
   * Rounds a number to 3 significant figures (e.g. 0.012345 -> 0.0123,
   * 1234.5 -> 1230), or returns 'NA' when it isn't numeric.
   */
  protected function sigFigs($value, int $figures = 3): string {
    if (!is_numeric($value)) {
      return 'NA';
    }
    $value = (float) $value;
    if ($value == 0.0) {
      return '0';
    }
    $decimals = $figures - 1 - (int) floor(log10(abs($value)));
    return (string) round($value, $decimals);
  }

  /**
   * Builds a numeric value cell (AUC/BMD10/BMD50).
   *
   * @param string $text
   *   The value to display (e.g. "0.1234" or "1.5/50").
   * @param string|null $flag_label
   *   Tooltip text for a failed-analysis indicator (e.g. "Failed BMD10
   *   Analysis"), or NULL to show no indicator.
   */
  protected function valueTextHtml(string $text, ?string $flag_label = NULL): string {
    $safe_text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $flag_html = '';
    if ($flag_label !== NULL) {
      $safe_flag_label = htmlspecialchars($flag_label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $flag_html = "<span class='value-text-flag' title=\"{$safe_flag_label}\"></span>";
    }

    return "<span class='value-text'>{$safe_text}</span>{$flag_html}";
  }

  /**
   * Builds the tooltip label for a failed BMD10/BMD50 analysis flag.
   *
   * @param string|null $flag
   *   The raw BMD10_Flag/BMD50_Flag value ('pass', 'fail', or NULL).
   */
  protected function bmdFlagLabel(?string $flag, string $which): ?string {
    return strtolower(trim((string) $flag)) === 'fail' ? "Failed {$which} Analysis" : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    // -------------------------------------------------------------------------
    // 1. Get and validate ?id= query parameter.
    // -------------------------------------------------------------------------
    $request      = $this->requestStack->getCurrentRequest();
    $raw_id       = $request->query->get('id', '');
    $sanitized_id = preg_replace('/[^0-9\-]/', '', $raw_id);

    if (!preg_match('/^\d+(-\d+)?$/', $sanitized_id)) {
      return ['#markup' => ''];
    }

    // -------------------------------------------------------------------------
    // 2. Confirm the sample has a complete BMD analysis for "any effect".
    // -------------------------------------------------------------------------
    $count = (int) $this->database
      ->query(
        "SELECT COUNT(zsxy.X_vals) AS count
         FROM view_zebrafishSampXYCoords zsxy
         INNER JOIN view_zebrafishSampDoseResponse zsdr
           ON (zsxy.Sample_ID = zsdr.Sample_ID AND zsxy.End_Point_Name = zsdr.End_Point_Name)
         INNER JOIN view_zebrafishSampBMDs zsbmd
           ON (zsxy.Sample_ID = zsbmd.Sample_ID AND zsxy.End_Point_Name = zsbmd.End_Point_Name)
         WHERE zsbmd.BMD10 IS NOT NULL
           AND zsxy.Sample_ID = :sample_id
           AND zsxy.End_Point_Name = 'any effect'",
        [':sample_id' => $sanitized_id]
      )
      ->fetchField();

    if ($count <= 0) {
      return ['#markup' => ''];
    }

    // -------------------------------------------------------------------------
    // 3. Fetch every known endpoint, joined against this sample's data
    //    (so endpoints with no data for this sample still list, unlinked),
    //    with two group-header pseudo-rows unioned in for the table sections.
    // -------------------------------------------------------------------------
    $sql = "SELECT
        CONCAT(UCASE(LEFT(cen.End_Point_Name, 1)), SUBSTRING(cen.End_Point_Name, 2)) AS Endpoint,
        LCASE(REPLACE(cen.End_Point_Name, ' ', '_')) AS end_point_name_cleaned,
        zsbmd.AUC_Norm AS AUC,
        zsbmd.BMD10,
        zsbmd.BMD10_Flag,
        zsbmd.BMD50,
        zsbmd.BMD50_Flag,
        zsbmd.Max_Dose AS Max_Dose,
        zsdr.End_Point_Name AS data_present,
        zed.description,
        zed.endPointLink,
        CASE
          WHEN cen.End_Point_Name IN ('Behavior transition', '5 day total movement') THEN 4
          When cen.End_Point_Name IN ('DNA Damage', 'Cytotoxicity', 'Mitochondrial Membrane Damage', 'Oxidative Stress') THEN 6
          ELSE 2
        END AS sort_order
      FROM view_chemical_endpoints cen
      LEFT JOIN view_zebrafishSampDoseResponse zsdr
        ON zsdr.End_Point_Name = cen.End_Point_Name AND zsdr.Sample_ID = :sample_id
      LEFT JOIN view_zebrafishSampXYCoords zsxy
        ON zsxy.Sample_ID = zsdr.Sample_ID AND zsxy.End_Point_Name = zsdr.End_Point_Name
      LEFT JOIN view_zebrafishSampBMDs zsbmd
        ON zsdr.Sample_ID = zsbmd.Sample_ID AND zsdr.End_Point_Name = zsbmd.End_Point_Name
      LEFT JOIN superfund_zebrafish_endpoint_descriptions zed
        ON zed.End_Point_Name = cen.End_Point_Name
      WHERE AUC_Norm IS NOT NULL
      UNION

      SELECT 'Morphological Endpoints', '', NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, 1

      UNION

      SELECT 'Behavioral Endpoints', '', NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, 3

      UNION

      SELECT 'Cellular Endpoints (Primary Human Cells)', '', NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, NULL, 5

      ORDER BY sort_order, Endpoint";

    $rows = $this->database
      ->query($sql, [':sample_id' => $sanitized_id])
      ->fetchAll();

    if (empty($rows)) {
      return ['#markup' => ''];
    }

    // -------------------------------------------------------------------------
    // 4. Build the table rows.
    // -------------------------------------------------------------------------
    $chart_id = 'chart-samp-zf-bmd-resp-' . $sanitized_id;

    $body_rows = [];
    foreach ($rows as $row) {
      if (in_array($row->Endpoint, ['Morphological Endpoints', 'Behavioral Endpoints', 'Cellular Endpoints (Primary Human Cells)'], TRUE)) {
        $body_rows[] = "<tr><td colspan='4'><b>" . htmlspecialchars($row->Endpoint, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b></td></tr>';
        continue;
      }

      $endpoint_name_text = htmlspecialchars($row->Endpoint ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
      $endpoint_description = htmlspecialchars($row->description ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

      $endpoint_name = $endpoint_description !== ''
        ? '<span class="endpoint-name-hover" title="' . $endpoint_description . '">' . $endpoint_name_text . '</span>'
        : $endpoint_name_text;

      $endpoint_links_html = $this->endpointLinksHtml($row->endPointLink ?? NULL);

      $has_data = !empty($row->data_present);

      // Values are shown to 3 significant figures: the AUC, and BMD over the
      // max dose for BMD10/BMD50 (e.g. 1.23/50).
      $max_dose = $this->sigFigs($row->Max_Dose);

      $auc_html = is_numeric($row->AUC) ? $this->valueTextHtml($this->sigFigs($row->AUC)) : 'NA';

      // A missing BMD10/BMD50 only means "No model found" when the endpoint
      // actually has an AUC; with no AUC there's no analysis at all, so it's
      // plain NA across the row.
      $missing_bmd_text = is_numeric($row->AUC) ? 'No model found' : 'NA';

      $bmd10_html = is_numeric($row->BMD10)
        ? $this->valueTextHtml(
            $this->sigFigs($row->BMD10) . '/' . $max_dose,
            $this->bmdFlagLabel($row->BMD10_Flag ?? NULL, 'BMD10')
          )
        : $missing_bmd_text;

      $bmd50_html = is_numeric($row->BMD50)
        ? $this->valueTextHtml(
            $this->sigFigs($row->BMD50) . '/' . $max_dose,
            $this->bmdFlagLabel($row->BMD50_Flag ?? NULL, 'BMD50')
          )
        : $missing_bmd_text;

      $endpoint_html = $has_data ? '<u>' . $endpoint_name . '</u>' : $endpoint_name;

      if ($has_data) {
        $key = htmlspecialchars($row->end_point_name_cleaned, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $open_link  = "<a class='endpoint-select' data-endpoint-key='{$key}'>";
        $close_link = '</a>';
      }
      else {
        $open_link  = '';
        $close_link = '';
      }

      $body_rows[] = "<tr>"
        . "<td>{$open_link}{$endpoint_html}{$close_link}{$endpoint_links_html}</td>"
        . "<td>{$open_link}{$auc_html}{$close_link}</td>"
        . "<td>{$open_link}{$bmd10_html}{$close_link}</td>"
        . "<td>{$open_link}{$bmd50_html}{$close_link}</td>"
        . '</tr>';
    }

    $descriptor = "<div class='zf-table element-descriptor'>"
      . '<strong>Endpoint Measurements Table:</strong> This table shows an '
      . '<strong>area under the curve </strong>(AUC) measurement for each modeled line.'
      . '</div>';

    $html = "<table id='endpoint-table' class='display'>"
      . "<thead><tr>"
      . "<th class='endpoint-table-name'>Endpoint</th>"
      . "<th class='endpoint-table-auc'>AUC</th>"
      . "<th class='endpoint-table-bmd10'>BMD10</th>"
      . "<th class='endpoint-table-bmd50'>BMD50</th>"
      . "</tr></thead>"
      . '<tbody>' . implode('', $body_rows) . '</tbody>'
      . '</table><br />'
      . $descriptor;

    // Red dot next to a BMD10/BMD50 value, shown when that endpoint's analysis
    // is flagged as failed. Injected here (rather than relying on sitewide
    // CSS) since .value-text-flag doesn't exist outside this block.
    // The AUC/BMD cells are wrapped in the row's click link, which the theme
    // underlines; only the endpoint name (first column) should be underlined.
    $css = "#endpoint-table td:not(:first-child) a.endpoint-select { text-decoration: none !important; }"
      . ".value-text-flag {"
      . 'display: inline-block;'
      . 'vertical-align: super;'
      . 'margin-left: 4px;'
      . 'width: 8px;'
      . 'height: 8px;'
      . 'border-radius: 50%;'
      . 'background: #d32f2f;'
      . 'cursor: help;'
      . '}';

    // -------------------------------------------------------------------------
    // 5. Inline script: delegate clicks on rows with a data-endpoint-key to
    //    the companion chart block's exposed render function.
    // -------------------------------------------------------------------------
    $js = <<<JS
(function init() {
  var table = document.getElementById('endpoint-table');
  if (!table) {
    setTimeout(init, 50);
    return;
  }

  table.addEventListener('click', function (event) {
    var target = event.target.closest('[data-endpoint-key]');
    if (!target) {
      return;
    }

    var render = null;
    if (window.superfundBlocks) {
      if (window.superfundBlocks.envSampZfBmdResp) {
        render = window.superfundBlocks.envSampZfBmdResp['{$chart_id}'];
      }
    }

    if (typeof render === 'function') {
      render(target.getAttribute('data-endpoint-key'));
    }
  });
})();
JS;

    return [
      '#type'     => 'markup',
      // Markup::create() marks $html as already-safe so Drupal skips its
      // Xss::filterAdmin() pass. Every dynamic value in $html is escaped
      // above, so nothing unescaped goes through.
      '#markup'   => Markup::create($html),
      '#attached' => [
        'html_head' => [
          [
            [
              '#type'  => 'html_tag',
              '#tag'   => 'style',
              '#value' => $css,
            ],
            'superfund_env_samp_zf_bmd_selector_style_' . $sanitized_id,
          ],
          [
            [
              '#type'  => 'html_tag',
              '#tag'   => 'script',
              '#value' => $js,
            ],
            'superfund_env_samp_zf_bmd_selector_init_' . $sanitized_id,
          ],
        ],
      ],
      '#cache' => [
        'contexts' => ['url.query_args:id'],
      ],
    ];
  }

}
