<?php

declare(strict_types=1);

namespace Psap\Component;

use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\InheritanceMap;

/**
 * DIコンテナへの登録を担うクラスを見分ける。
 *
 * 既知の基底クラスか、名指しされた型を継承していれば対象にする。名指しされた型そのものも対象にする。
 * 既定の基底クラスは、その名前だけでは対象にしない。フレームワーク自身を解析したときに、
 * 登録をしない基底クラスまで含めないため。
 */
final readonly class WiringClassifier
{
    /** @var list<string> */
    public const array DEFAULT_BASES = [
        'Illuminate\\Support\\ServiceProvider',
        'Illuminate\\Support\\AggregateServiceProvider',
        'Illuminate\\Foundation\\Support\\Providers\\AuthServiceProvider',
        'Illuminate\\Foundation\\Support\\Providers\\EventServiceProvider',
        'Illuminate\\Foundation\\Support\\Providers\\RouteServiceProvider',
        'Symfony\\Component\\HttpKernel\\Bundle\\Bundle',
        'Symfony\\Component\\HttpKernel\\Bundle\\AbstractBundle',
        'Symfony\\Component\\DependencyInjection\\Extension\\Extension',
        'Symfony\\Component\\DependencyInjection\\Extension\\AbstractExtension',
        'Symfony\\Component\\HttpKernel\\DependencyInjection\\Extension',
        'Symfony\\Component\\HttpKernel\\DependencyInjection\\ConfigurableExtension',
    ];

    /**
     * @param list<string> $compositionRoots 名指しされた型の FQCN（先頭の `\` なし）
     */
    public function __construct(
        private InheritanceMap $inheritance,
        private array $compositionRoots = [],
    ) {
    }

    public function isWiring(string $fqcn): bool
    {
        foreach ($this->compositionRoots as $root) {
            if (strcasecmp($root, $fqcn) === 0) {
                return true;
            }
        }

        return $this->inheritance->isDescendantOf($fqcn, [...self::DEFAULT_BASES, ...$this->compositionRoots]);
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @return list<string> 宣言どおりの表記の FQCN（昇順、重複なし）
     */
    public function wiringClasses(array $classInfos): array
    {
        $names = [];
        foreach ($classInfos as $classInfo) {
            if ($this->isWiring($classInfo->fqcn)) {
                $names[] = $classInfo->fqcn;
            }
        }
        $names = array_unique($names);
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * 解析対象に型がなく、継承するクラスもない名指しを返す。
     *
     * @param list<ClassInfo> $classInfos
     * @return list<string>
     */
    public function unmatchedCompositionRoots(array $classInfos): array
    {
        return array_values(array_filter(
            $this->compositionRoots,
            fn (string $root): bool => !$this->matchesAnyType($root, $classInfos),
        ));
    }

    /**
     * @param list<ClassInfo> $classInfos
     */
    private function matchesAnyType(string $root, array $classInfos): bool
    {
        foreach ($classInfos as $classInfo) {
            if (strcasecmp($classInfo->fqcn, $root) === 0 || $this->inheritance->isDescendantOf($classInfo->fqcn, [$root])) {
                return true;
            }
        }

        return false;
    }
}
