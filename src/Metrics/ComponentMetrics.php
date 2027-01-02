<?php

declare(strict_types=1);

namespace Psap\Metrics;

use Psap\Component\Component;

/**
 * 1コンポーネント分の計測結果。
 */
final readonly class ComponentMetrics
{
    /**
     * @param Component $component 計測対象のコンポーネント
     * @param int $ca ファン・イン（Ca）: 外部から自コンポーネントに依存しているクラス数
     * @param int $ce ファン・アウト（Ce）: 自コンポーネントから外部に依存しているクラス数
     * @param float $instability 不安定さ（I） = Ce / (Ca + Ce)
     * @param float $abstractness 抽象度（A） = 抽象型数 / 総型数
     * @param float $distance 主系列からの距離（D） = |A + I - 1|
     * @param Zone $zone 苦痛ゾーン・無駄ゾーンの判定結果
     * @param bool $dependencyMetricsEvaluable コンポーネント間のCa / Ce / I / Dを評価できるか
     * @param int $exposedTypeCount ほかのコンポーネントから参照されている型の数
     * @param float|null $exposedAbstractness 利用元から見える抽象度: 参照されている型のうち、抽象側に数える型の割合。参照されている型がなければ null
     * @param float|null $exposedDistance 利用元から見える抽象度で計算した主系列からの距離 = |exposedAbstractness + I - 1|。参照されている型がなければ null
     * @param Zone|null $exposedZone 利用元から見える抽象度でのゾーンの判定結果。参照されている型がなければ null
     */
    public function __construct(
        public Component $component,
        public int $ca,
        public int $ce,
        public float $instability,
        public float $abstractness,
        public float $distance,
        public Zone $zone,
        public bool $dependencyMetricsEvaluable = true,
        public int $exposedTypeCount = 0,
        public ?float $exposedAbstractness = null,
        public ?float $exposedDistance = null,
        public ?Zone $exposedZone = null,
    ) {
    }
}
