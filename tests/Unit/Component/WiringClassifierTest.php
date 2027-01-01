<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Component;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyAnalyzer;
use Psap\Analyzer\DependencyEvidence;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\InheritanceMap;
use Psap\Analyzer\TypeKind;
use Psap\Component\WiringClassifier;

final class WiringClassifierTest extends TestCase
{
    #[DataProvider('defaultBaseProvider')]
    public function testDetectsDescendantsOfKnownBaseClasses(string $base): void
    {
        $classifier = $this->classifier([$this->type('App\\Child', [[$base, DependencyKind::Extends]])]);

        self::assertTrue($classifier->isWiring('App\\Child'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function defaultBaseProvider(): iterable
    {
        $bases = [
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
        foreach ($bases as $base) {
            yield $base => [$base];
        }
    }

    public function testDoesNotJudgeByClassName(): void
    {
        $classifier = $this->classifier([$this->type('App\\BillingServiceProvider')]);

        self::assertFalse($classifier->isWiring('App\\BillingServiceProvider'));
    }

    public function testDetectsUnknownBaseOnlyWhenNamed(): void
    {
        $classInfos = [$this->type('App\\Child', [['Vendor\\PackageProvider', DependencyKind::Extends]])];

        self::assertFalse($this->classifier($classInfos)->isWiring('App\\Child'));
        self::assertTrue($this->classifier($classInfos, ['Vendor\\PackageProvider'])->isWiring('App\\Child'));
    }

    #[DataProvider('typeKindProvider')]
    public function testDetectsNamedTypeItselfRegardlessOfKind(TypeKind $kind): void
    {
        $classifier = $this->classifier([$this->type('App\\Root', kind: $kind)], ['App\\Root']);

        self::assertTrue($classifier->isWiring('App\\Root'));
    }

    /**
     * @return iterable<string, array{TypeKind}>
     */
    public static function typeKindProvider(): iterable
    {
        yield 'class' => [TypeKind::ConcreteClass];
        yield 'abstract class' => [TypeKind::AbstractClass];
        yield 'trait' => [TypeKind::Trait_];
        yield 'interface' => [TypeKind::Interface_];
        yield 'enum' => [TypeKind::Enum_];
    }

    public function testDetectsDirectAndIndirectDescendantsOfNamedType(): void
    {
        $classifier = $this->classifier([
            $this->type('App\\Root'),
            $this->type('App\\Child', [['App\\Root', DependencyKind::Extends]]),
            $this->type('App\\Grandchild', [['App\\Child', DependencyKind::Extends]]),
        ], ['App\\Root']);

        self::assertTrue($classifier->isWiring('App\\Child'));
        self::assertTrue($classifier->isWiring('App\\Grandchild'));
    }

    public function testDoesNotDetectKnownBaseClassItselfUnlessNamed(): void
    {
        $base = 'Illuminate\\Support\\ServiceProvider';
        $classInfos = [$this->type($base, kind: TypeKind::AbstractClass)];

        self::assertFalse($this->classifier($classInfos)->isWiring($base));
        self::assertTrue($this->classifier($classInfos, [$base])->isWiring($base));
    }

    public function testDetectsKnownBaseClassInheritingAnotherKnownBaseClass(): void
    {
        $classifier = $this->classifier([
            $this->type('Illuminate\\Support\\ServiceProvider', kind: TypeKind::AbstractClass),
            $this->type('Illuminate\\Support\\AggregateServiceProvider', [
                ['Illuminate\\Support\\ServiceProvider', DependencyKind::Extends],
            ]),
        ]);

        self::assertTrue($classifier->isWiring('Illuminate\\Support\\AggregateServiceProvider'));
        self::assertFalse($classifier->isWiring('Illuminate\\Support\\ServiceProvider'));
    }

    public function testDoesNotDetectImplementationsOfNamedInterface(): void
    {
        $classifier = $this->classifier([
            $this->type('App\\Registers', kind: TypeKind::Interface_),
            $this->type('App\\Implementation', [['App\\Registers', DependencyKind::Implements]]),
        ], ['App\\Registers']);

        self::assertFalse($classifier->isWiring('App\\Implementation'));
    }

    public function testDoesNotDetectTraitUsedByWiringClassUnlessNamed(): void
    {
        $classInfos = [
            $this->type('App\\Provider', [
                ['Illuminate\\Support\\ServiceProvider', DependencyKind::Extends],
                ['App\\Boots', DependencyKind::TraitUse],
            ]),
            $this->type('App\\Boots', kind: TypeKind::Trait_),
        ];

        self::assertTrue($this->classifier($classInfos)->isWiring('App\\Provider'));
        self::assertFalse($this->classifier($classInfos)->isWiring('App\\Boots'));
        self::assertTrue($this->classifier($classInfos, ['App\\Boots'])->isWiring('App\\Boots'));
    }

    public function testIgnoresLetterCaseOfNamedType(): void
    {
        $classifier = $this->classifier([
            $this->type('App\\Root'),
            $this->type('App\\Child', [['App\\Root', DependencyKind::Extends]]),
        ], ['app\\ROOT']);

        self::assertTrue($classifier->isWiring('App\\Root'));
        self::assertTrue($classifier->isWiring('App\\Child'));
    }

    public function testListsWiringClassesInAscendingOrderAsDeclared(): void
    {
        $provider = [['Illuminate\\Support\\ServiceProvider', DependencyKind::Extends]];
        $classInfos = [
            $this->type('App\\Shop\\ShopProvider', $provider),
            $this->type('App\\Order'),
            $this->type('App\\Billing\\BillingProvider', $provider),
            $this->type('App\\Mail\\MailProvider', $provider),
        ];

        foreach ([$classInfos, array_reverse($classInfos)] as $input) {
            self::assertSame(
                ['App\\Billing\\BillingProvider', 'App\\Mail\\MailProvider', 'App\\Shop\\ShopProvider'],
                $this->classifier($input)->wiringClasses($input),
            );
        }
    }

    public function testListsNothingWhenNoClassIsWiring(): void
    {
        $classInfos = [$this->type('App\\Order')];

        self::assertSame([], $this->classifier($classInfos)->wiringClasses($classInfos));
    }

    /**
     * 種別が食い違う重複宣言は、先に読んだ種別が残る。
     *
     * @param list<string> $files
     * @param list<string> $expected
     */
    #[DataProvider('kindConflictProvider')]
    public function testFollowsTheKindKeptByMergedDeclarations(array $files, array $expected): void
    {
        $directory = sys_get_temp_dir() . '/psap-wiring-classifier-' . uniqid();
        mkdir($directory);
        file_put_contents(
            $directory . '/class.php',
            "<?php\nnamespace App;\nclass Registrar extends \\Illuminate\\Support\\ServiceProvider {}\n",
        );
        file_put_contents($directory . '/interface.php', "<?php\nnamespace App;\ninterface Registrar {}\n");

        try {
            $classInfos = (new DependencyAnalyzer(sourceRoots: [$directory]))->analyze(array_map(
                static fn (string $file): string => $directory . '/' . $file,
                $files,
            ))->classInfos;
        } finally {
            unlink($directory . '/class.php');
            unlink($directory . '/interface.php');
            rmdir($directory);
        }

        self::assertCount(1, $classInfos);
        self::assertSame($expected, $this->classifier($classInfos)->wiringClasses($classInfos));
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function kindConflictProvider(): iterable
    {
        yield 'class first' => [['class.php', 'interface.php'], ['App\\Registrar']];
        yield 'interface first' => [['interface.php', 'class.php'], []];
    }

    public function testReportsNamedTypesThatMatchNothing(): void
    {
        $classInfos = [
            $this->type('App\\Declared'),
            $this->type('App\\Child', [['Vendor\\InheritedOnly', DependencyKind::Extends]]),
            $this->type('App\\Implementation', [['Vendor\\ImplementedOnly', DependencyKind::Implements]]),
        ];
        $classifier = $this->classifier($classInfos, [
            'App\\Missing',
            'app\\DECLARED',
            'vendor\\INHERITEDONLY',
            'Vendor\\ImplementedOnly',
        ]);

        self::assertSame(['App\\Missing', 'Vendor\\ImplementedOnly'], $classifier->unmatchedCompositionRoots($classInfos));
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @param list<string> $compositionRoots
     */
    private function classifier(array $classInfos, array $compositionRoots = []): WiringClassifier
    {
        return new WiringClassifier(InheritanceMap::fromClassInfos($classInfos), $compositionRoots);
    }

    /**
     * @param list<array{string, DependencyKind}> $references
     */
    private function type(string $fqcn, array $references = [], TypeKind $kind = TypeKind::ConcreteClass): ClassInfo
    {
        return new ClassInfo($fqcn, $kind, '/dummy.php', [], array_map(
            static fn (array $reference): DependencyEvidence => new DependencyEvidence($reference[0], $reference[1], 'dummy.php', 1),
            $references,
        ));
    }
}
