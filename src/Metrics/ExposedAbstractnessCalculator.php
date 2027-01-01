<?php

declare(strict_types=1);

namespace Psap\Metrics;

use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\TypeKind;

/**
 * 利用元から見える抽象度（ほかのコンポーネントから参照されている型だけで数えた抽象度）を計算する。
 *
 * A とは別の値として足すだけで、Ca / Ce / I / A / D / ゾーンは変えない。
 */
final readonly class ExposedAbstractnessCalculator
{
    /**
     * @param list<string> $ignoredSourceFqcns 参照を数えないクラスの FQCN（大文字小文字は区別しない）
     */
    public function __construct(
        private ClassEnumClassifier $classEnums,
        private array $ignoredSourceFqcns = [],
    ) {
    }

    /**
     * @param list<ComponentMetrics> $componentMetrics
     * @return list<ComponentMetrics> 渡された順のまま
     */
    public function calculate(array $componentMetrics): array
    {
        $referencedFqcns = $this->referencedFqcns($componentMetrics);

        return array_map(
            fn (ComponentMetrics $metrics): ComponentMetrics => $this->calculateFor($metrics, $referencedFqcns),
            $componentMetrics,
        );
    }

    /**
     * ほかのコンポーネントから参照されている型を、全クラスの依存を1回ずつたどって集める。
     *
     * @param list<ComponentMetrics> $componentMetrics
     * @return array<string, true> 小文字の FQCN をキーにした集合
     */
    private function referencedFqcns(array $componentMetrics): array
    {
        $componentNameByFqcn = [];
        foreach ($componentMetrics as $metrics) {
            foreach ($metrics->component->classInfos as $classInfo) {
                $componentNameByFqcn[strtolower($classInfo->fqcn)] = $metrics->component->name;
            }
        }

        $ignoredSources = array_fill_keys(array_map(strtolower(...), $this->ignoredSourceFqcns), true);
        $referencedFqcns = [];
        foreach ($componentMetrics as $metrics) {
            foreach ($metrics->component->classInfos as $classInfo) {
                if (isset($ignoredSources[strtolower($classInfo->fqcn)])) {
                    continue;
                }

                foreach ($classInfo->dependencies as $dependency) {
                    $target = strtolower($dependency);
                    $targetComponentName = $componentNameByFqcn[$target] ?? null;
                    if ($targetComponentName !== null && $targetComponentName !== $metrics->component->name) {
                        $referencedFqcns[$target] = true;
                    }
                }
            }
        }

        return $referencedFqcns;
    }

    /**
     * @param array<string, true> $referencedFqcns
     */
    private function calculateFor(ComponentMetrics $metrics, array $referencedFqcns): ComponentMetrics
    {
        $exposedTypeCount = 0;
        $abstractTypeCount = 0;
        foreach ($metrics->component->classInfos as $classInfo) {
            if (!isset($referencedFqcns[strtolower($classInfo->fqcn)])) {
                continue;
            }

            ++$exposedTypeCount;
            if ($this->countsAsAbstract($classInfo)) {
                ++$abstractTypeCount;
            }
        }

        $exposedAbstractness = $exposedTypeCount === 0 ? null : $abstractTypeCount / $exposedTypeCount;

        return new ComponentMetrics(
            component: $metrics->component,
            ca: $metrics->ca,
            ce: $metrics->ce,
            instability: $metrics->instability,
            abstractness: $metrics->abstractness,
            distance: $metrics->distance,
            zone: $metrics->zone,
            dependencyMetricsEvaluable: $metrics->dependencyMetricsEvaluable,
            exposedTypeCount: $exposedTypeCount,
            exposedAbstractness: $exposedAbstractness,
            exposedDistance: $exposedAbstractness === null
                ? null
                : abs($exposedAbstractness + $metrics->instability - 1.0),
            exposedZone: $exposedAbstractness === null
                ? null
                : Zone::determine($metrics->instability, $exposedAbstractness),
        );
    }

    /**
     * 抽象側に数える型か。A（TypeKind::isAbstract）と違い、enum と、クラスで作ったenumも数える。
     */
    private function countsAsAbstract(ClassInfo $classInfo): bool
    {
        return match ($classInfo->kind) {
            TypeKind::Interface_, TypeKind::AbstractClass, TypeKind::Enum_ => true,
            TypeKind::ConcreteClass => $this->classEnums->isClassEnum($classInfo),
            TypeKind::Trait_ => false,
        };
    }
}
