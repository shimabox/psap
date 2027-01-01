<?php

declare(strict_types=1);

namespace Psap\Metrics;

use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\InheritanceMap;
use Psap\Analyzer\TypeKind;

/**
 * クラスで作ったenumを見分ける。
 *
 * 既知の基底クラスか、名指しされた型を継承する具象クラスを対象にする。名指しされた型そのものも、具象クラスなら対象にする。
 * 既定の基底クラスは、その名前だけでは対象にしない。どれも抽象クラスなので、
 * 解析対象にあれば抽象クラスとして数えられる。
 */
final readonly class ClassEnumClassifier
{
    /** @var list<string> */
    public const array DEFAULT_BASES = [
        'MyCLabs\\Enum\\Enum',
        'BenSampo\\Enum\\Enum',
        'BenSampo\\Enum\\FlaggedEnum',
        'Spatie\\Enum\\Enum',
        'Spatie\\Enum\\Laravel\\Enum',
        'MabeEnum\\Enum',
        'DASPRiD\\Enum\\AbstractEnum',
    ];

    /**
     * @param list<string> $enumBases 名指しされた型の FQCN（先頭の `\` なし）
     */
    public function __construct(
        private InheritanceMap $inheritance,
        private array $enumBases = [],
    ) {
    }

    public function isClassEnum(ClassInfo $classInfo): bool
    {
        if ($classInfo->kind !== TypeKind::ConcreteClass) {
            return false;
        }

        foreach ($this->enumBases as $base) {
            if (strcasecmp($base, $classInfo->fqcn) === 0) {
                return true;
            }
        }

        return $this->inheritance->isDescendantOf($classInfo->fqcn, [...self::DEFAULT_BASES, ...$this->enumBases]);
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @return list<string> 宣言どおりの表記の FQCN（昇順、重複なし）
     */
    public function classEnums(array $classInfos): array
    {
        $names = [];
        foreach ($classInfos as $classInfo) {
            if ($this->isClassEnum($classInfo)) {
                $names[] = $classInfo->fqcn;
            }
        }
        $names = array_unique($names);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * 解析対象に型がなく、継承するクラスもない名指しを返す。型の種別は問わない。
     *
     * @param list<ClassInfo> $classInfos
     * @return list<string>
     */
    public function unmatchedEnumBases(array $classInfos): array
    {
        return array_values(array_filter(
            $this->enumBases,
            fn (string $base): bool => !$this->matchesAnyType($base, $classInfos),
        ));
    }

    /**
     * @param list<ClassInfo> $classInfos
     */
    private function matchesAnyType(string $base, array $classInfos): bool
    {
        foreach ($classInfos as $classInfo) {
            if (strcasecmp($classInfo->fqcn, $base) === 0 || $this->inheritance->isDescendantOf($classInfo->fqcn, [$base])) {
                return true;
            }
        }

        return false;
    }
}
