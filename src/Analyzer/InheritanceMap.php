<?php

declare(strict_types=1);

namespace Psap\Analyzer;

/**
 * クラスの継承の対応表。
 *
 * インターフェイスの継承にも DependencyKind::Extends が付くため、対象は class に限る。
 * 解析対象外の親も、名前だけは根拠に残っているので照合できる。
 */
final readonly class InheritanceMap
{
    /**
     * @param array<string, list<string>> $parentsByChild 子 → 親の一覧（どちらも小文字）
     */
    private function __construct(
        private array $parentsByChild,
    ) {
    }

    /**
     * @param list<ClassInfo> $classInfos
     */
    public static function fromClassInfos(array $classInfos): self
    {
        $parentsByChild = [];
        foreach ($classInfos as $classInfo) {
            if ($classInfo->kind !== TypeKind::AbstractClass && $classInfo->kind !== TypeKind::ConcreteClass) {
                continue;
            }

            // 重複宣言を統合した ClassInfo は、親を複数持つことがある
            foreach ($classInfo->dependencyEvidence as $evidence) {
                if ($evidence->kind === DependencyKind::Extends) {
                    $parentsByChild[strtolower($classInfo->fqcn)][] = strtolower($evidence->targetFqcn);
                }
            }
        }

        return new self($parentsByChild);
    }

    /**
     * $bases のどれかを、直接または間接に継承しているか。自分自身は子孫に含めない。
     *
     * @param list<string> $bases 先頭の `\` はあってもなくてもよい
     */
    public function isDescendantOf(string $fqcn, array $bases): bool
    {
        $baseNames = [];
        foreach ($bases as $base) {
            $baseNames[strtolower(ltrim($base, '\\'))] = true;
        }

        $start = strtolower($fqcn);
        $visited = [$start => true];
        $pending = $this->parentsByChild[$start] ?? [];
        while ($pending !== []) {
            $current = array_pop($pending);
            if (isset($visited[$current])) {
                continue;
            }
            if (isset($baseNames[$current])) {
                return true;
            }

            $visited[$current] = true;
            array_push($pending, ...($this->parentsByChild[$current] ?? []));
        }

        return false;
    }
}
