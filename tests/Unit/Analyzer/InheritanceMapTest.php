<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Analyzer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyEvidence;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\InheritanceMap;
use Psap\Analyzer\TypeKind;

final class InheritanceMapTest extends TestCase
{
    public function testMatchesParentOutsideTheAnalyzedSetByName(): void
    {
        $map = InheritanceMap::fromClassInfos([$this->extending('App\\Child', ['Vendor\\Base'])]);

        self::assertTrue($map->isDescendantOf('App\\Child', ['Vendor\\Base']));
        self::assertTrue($map->isDescendantOf('App\\Child', ['\\Vendor\\Base']));
        self::assertFalse($map->isDescendantOf('App\\Child', ['Vendor\\Other']));
    }

    #[DataProvider('classKindProvider')]
    public function testFollowsParentsThroughIntermediateClass(TypeKind $intermediateKind): void
    {
        $map = InheritanceMap::fromClassInfos([
            $this->extending('App\\Child', ['App\\Middle']),
            $this->extending('App\\Middle', ['Vendor\\Base'], $intermediateKind),
        ]);

        self::assertTrue($map->isDescendantOf('App\\Child', ['Vendor\\Base']));
        self::assertTrue($map->isDescendantOf('App\\Middle', ['Vendor\\Base']));
    }

    /**
     * @return iterable<string, array{TypeKind}>
     */
    public static function classKindProvider(): iterable
    {
        yield 'abstract class' => [TypeKind::AbstractClass];
        yield 'concrete class' => [TypeKind::ConcreteClass];
    }

    #[DataProvider('letterCaseProvider')]
    public function testIgnoresLetterCase(string $child, string $middleReference, string $base): void
    {
        $map = InheritanceMap::fromClassInfos([
            $this->extending('App\\Child', [$middleReference]),
            $this->extending('App\\Middle', ['Vendor\\Base']),
        ]);

        self::assertTrue($map->isDescendantOf($child, [$base]));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function letterCaseProvider(): iterable
    {
        yield 'child' => ['APP\\child', 'App\\Middle', 'Vendor\\Base'];
        yield 'intermediate parent' => ['App\\Child', 'app\\MIDDLE', 'Vendor\\Base'];
        yield 'base' => ['App\\Child', 'App\\Middle', 'vendor\\BASE'];
    }

    #[DataProvider('nonClassKindProvider')]
    public function testIgnoresTypesOtherThanClasses(TypeKind $kind): void
    {
        $map = InheritanceMap::fromClassInfos([$this->extending('App\\Child', ['Vendor\\Base'], $kind)]);

        self::assertFalse($map->isDescendantOf('App\\Child', ['Vendor\\Base']));
    }

    /**
     * @return iterable<string, array{TypeKind}>
     */
    public static function nonClassKindProvider(): iterable
    {
        yield 'interface' => [TypeKind::Interface_];
        yield 'trait' => [TypeKind::Trait_];
        yield 'enum' => [TypeKind::Enum_];
    }

    #[DataProvider('nonExtendsKindProvider')]
    public function testIgnoresDependenciesOtherThanExtends(DependencyKind $dependencyKind): void
    {
        $map = InheritanceMap::fromClassInfos([
            $this->type('App\\Child', TypeKind::ConcreteClass, [['Vendor\\Base', $dependencyKind]]),
        ]);

        self::assertFalse($map->isDescendantOf('App\\Child', ['Vendor\\Base']));
    }

    /**
     * @return iterable<string, array{DependencyKind}>
     */
    public static function nonExtendsKindProvider(): iterable
    {
        yield 'implements' => [DependencyKind::Implements];
        yield 'trait use' => [DependencyKind::TraitUse];
        yield 'new' => [DependencyKind::New];
        yield 'static call' => [DependencyKind::StaticCall];
    }

    public function testKeepsEveryParentOfMergedDeclarations(): void
    {
        $map = InheritanceMap::fromClassInfos([$this->extending('App\\Child', ['Vendor\\First', 'Vendor\\Second'])]);

        self::assertTrue($map->isDescendantOf('App\\Child', ['Vendor\\First']));
        self::assertTrue($map->isDescendantOf('App\\Child', ['Vendor\\Second']));
    }

    public function testChecksEveryBase(): void
    {
        $map = InheritanceMap::fromClassInfos([$this->extending('App\\Child', ['Vendor\\Base'])]);

        self::assertTrue($map->isDescendantOf('App\\Child', ['Vendor\\Base', 'Vendor\\Other']));
        self::assertTrue($map->isDescendantOf('App\\Child', ['Vendor\\Other', 'Vendor\\Base']));
        self::assertFalse($map->isDescendantOf('App\\Child', []));
    }

    public function testStopsOnCircularInheritance(): void
    {
        $map = InheritanceMap::fromClassInfos([
            $this->extending('App\\A', ['App\\B']),
            $this->extending('App\\B', ['App\\A']),
        ]);

        self::assertFalse($map->isDescendantOf('App\\A', ['Vendor\\Base']));
        self::assertFalse($map->isDescendantOf('App\\A', ['App\\A']));
    }

    public function testFindsBaseReachableFromCircularInheritance(): void
    {
        // どちらの親を先にたどっても見つかること
        foreach ([['App\\A', 'Vendor\\Base'], ['Vendor\\Base', 'App\\A']] as $parents) {
            $map = InheritanceMap::fromClassInfos([
                $this->extending('App\\A', ['App\\B']),
                $this->extending('App\\B', $parents),
            ]);

            self::assertTrue($map->isDescendantOf('App\\A', ['Vendor\\Base']));
        }
    }

    public function testDoesNotIncludeTheTypeItselfOrUnknownNames(): void
    {
        $map = InheritanceMap::fromClassInfos([$this->extending('App\\Child', ['Vendor\\Base'])]);

        self::assertFalse($map->isDescendantOf('App\\Child', ['App\\Child']));
        self::assertFalse($map->isDescendantOf('Vendor\\Base', ['Vendor\\Base']));
        self::assertFalse($map->isDescendantOf('App\\Unknown', ['Vendor\\Base']));
    }

    public function testClassWithoutEvidenceHasNoParent(): void
    {
        $map = InheritanceMap::fromClassInfos([
            new ClassInfo('App\\Child', TypeKind::ConcreteClass, '/dummy.php', ['Vendor\\Base']),
        ]);

        self::assertFalse($map->isDescendantOf('App\\Child', ['Vendor\\Base']));
    }

    /**
     * @param list<string> $parents
     */
    private function extending(string $fqcn, array $parents, TypeKind $kind = TypeKind::ConcreteClass): ClassInfo
    {
        return $this->type($fqcn, $kind, array_map(
            static fn (string $parent): array => [$parent, DependencyKind::Extends],
            $parents,
        ));
    }

    /**
     * @param list<array{string, DependencyKind}> $references
     */
    private function type(string $fqcn, TypeKind $kind, array $references): ClassInfo
    {
        return new ClassInfo($fqcn, $kind, '/dummy.php', [], array_map(
            static fn (array $reference): DependencyEvidence => new DependencyEvidence($reference[0], $reference[1], 'dummy.php', 1),
            $references,
        ));
    }
}
