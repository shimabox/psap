<?php

declare(strict_types=1);

namespace Psap\Tests\Unit\Metrics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psap\Analyzer\ClassInfo;
use Psap\Analyzer\DependencyEvidence;
use Psap\Analyzer\DependencyKind;
use Psap\Analyzer\InheritanceMap;
use Psap\Analyzer\TypeKind;
use Psap\Metrics\ClassEnumClassifier;

final class ClassEnumClassifierTest extends TestCase
{
    private const array KNOWN_BASES = [
        'MyCLabs\\Enum\\Enum',
        'BenSampo\\Enum\\Enum',
        'BenSampo\\Enum\\FlaggedEnum',
        'Spatie\\Enum\\Enum',
        'Spatie\\Enum\\Laravel\\Enum',
        'MabeEnum\\Enum',
        'DASPRiD\\Enum\\AbstractEnum',
    ];

    public function testKnownBaseClassesAreFixed(): void
    {
        self::assertSame(self::KNOWN_BASES, ClassEnumClassifier::DEFAULT_BASES);
    }

    #[DataProvider('knownBaseProvider')]
    public function testDetectsDirectChildrenOfKnownBaseClasses(string $base): void
    {
        $status = $this->type('App\\Status', $base);

        self::assertTrue($this->classifier([$status])->isClassEnum($status));
    }

    /**
     * 実際の基底クラスは抽象クラスだが、具象として宣言されていても、名前だけでは対象にしない。
     */
    #[DataProvider('knownBaseProvider')]
    public function testDoesNotDetectKnownBaseClassItself(string $base): void
    {
        foreach ([TypeKind::AbstractClass, TypeKind::ConcreteClass] as $kind) {
            $type = $this->type($base, kind: $kind);

            self::assertFalse($this->classifier([$type])->isClassEnum($type));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function knownBaseProvider(): iterable
    {
        foreach (self::KNOWN_BASES as $base) {
            yield $base => [$base];
        }
    }

    public function testDetectsIndirectDescendantsOfKnownBaseClasses(): void
    {
        $base = $this->type('App\\BaseEnum', 'MyCLabs\\Enum\\Enum', TypeKind::AbstractClass);
        $middle = $this->type('App\\StatusEnum', 'App\\BaseEnum', TypeKind::AbstractClass);
        $status = $this->type('App\\OrderStatus', 'App\\StatusEnum');
        $classInfos = [$base, $middle, $status];

        self::assertSame(['App\\OrderStatus'], $this->classifier($classInfos)->classEnums($classInfos));
    }

    public function testDetectsNamedConcreteClassAndItsDescendants(): void
    {
        $classInfos = [
            $this->type('App\\ConstList'),
            $this->type('App\\Status', 'App\\ConstList'),
            $this->type('App\\OrderStatus', 'App\\Status'),
            $this->type('App\\Order'),
        ];

        self::assertSame([], $this->classifier($classInfos)->classEnums($classInfos));
        self::assertSame(
            ['App\\ConstList', 'App\\OrderStatus', 'App\\Status'],
            $this->classifier($classInfos, ['App\\ConstList'])->classEnums($classInfos),
        );
    }

    #[DataProvider('otherKindProvider')]
    public function testDetectsOnlyConcreteClasses(TypeKind $kind): void
    {
        $named = $this->type('App\\Named', kind: $kind);
        $inheriting = $this->type('App\\Inheriting', 'MyCLabs\\Enum\\Enum', $kind);
        $classifier = $this->classifier([$named, $inheriting], ['App\\Named']);

        self::assertFalse($classifier->isClassEnum($named));
        self::assertFalse($classifier->isClassEnum($inheriting));
    }

    /**
     * @return iterable<string, array{TypeKind}>
     */
    public static function otherKindProvider(): iterable
    {
        yield 'interface' => [TypeKind::Interface_];
        yield 'trait' => [TypeKind::Trait_];
        yield 'abstract class' => [TypeKind::AbstractClass];
        yield 'enum' => [TypeKind::Enum_];
    }

    public function testIgnoresLeadingBackslashAndLetterCaseOfBaseNames(): void
    {
        $base = $this->type('App\\ConstList');
        $child = $this->type('App\\Status', 'App\\ConstList');
        $known = $this->type('App\\Color', 'myclabs\\ENUM\\enum');
        $classInfos = [$base, $child, $known];

        self::assertTrue($this->classifier($classInfos)->isClassEnum($known));
        self::assertTrue($this->classifier($classInfos, ['app\\CONSTLIST'])->isClassEnum($base));
        self::assertTrue($this->classifier($classInfos, ['app\\CONSTLIST'])->isClassEnum($child));
        self::assertTrue($this->classifier($classInfos, ['\\App\\ConstList'])->isClassEnum($child));
    }

    public function testListsClassEnumsInAscendingOrderWithoutDuplicatesAsDeclared(): void
    {
        $classInfos = [
            $this->type('App\\Shop\\ShopStatus', 'MyCLabs\\Enum\\Enum'),
            $this->type('App\\Order'),
            $this->type('App\\Billing\\BillingStatus', 'Spatie\\Enum\\Enum'),
            $this->type('App\\Shop\\ShopStatus', 'MyCLabs\\Enum\\Enum'),
        ];

        foreach ([$classInfos, array_reverse($classInfos)] as $input) {
            self::assertSame(
                ['App\\Billing\\BillingStatus', 'App\\Shop\\ShopStatus'],
                $this->classifier($input)->classEnums($input),
            );
        }
    }

    public function testReportsNamedBasesThatMatchNothing(): void
    {
        $classInfos = [
            $this->type('App\\Declared', kind: TypeKind::Interface_),
            $this->type('App\\Status', 'Vendor\\InheritedOnly', TypeKind::AbstractClass),
        ];
        $classifier = $this->classifier($classInfos, [
            'App\\Missing',
            'app\\DECLARED',
            'vendor\\INHERITEDONLY',
            'MyCLabs\\Enum\\Enum',
        ]);

        self::assertSame(['App\\Missing', 'MyCLabs\\Enum\\Enum'], $classifier->unmatchedEnumBases($classInfos));
    }

    /**
     * @param list<ClassInfo> $classInfos
     * @param list<string> $enumBases
     */
    private function classifier(array $classInfos, array $enumBases = []): ClassEnumClassifier
    {
        return new ClassEnumClassifier(InheritanceMap::fromClassInfos($classInfos), $enumBases);
    }

    private function type(string $fqcn, ?string $parent = null, TypeKind $kind = TypeKind::ConcreteClass): ClassInfo
    {
        return new ClassInfo($fqcn, $kind, '/dummy.php', [], $parent === null ? [] : [
            new DependencyEvidence($parent, DependencyKind::Extends, 'dummy.php', 1),
        ]);
    }
}
