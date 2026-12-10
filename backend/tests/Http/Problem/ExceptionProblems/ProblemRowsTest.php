<?php

declare(strict_types=1);

namespace App\Tests\Http\Problem\ExceptionProblems;

use App\Http\Problem\ExceptionProblems\ExceptionProblemsInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProblemRowsTest extends TestCase
{
    #[DataProvider('closureRows')]
    public function testAClosureRowTakesTheExceptionItsKeyNames(string $exceptionClass, \Closure $row): void
    {
        $parameters = (new \ReflectionFunction($row))->getParameters();
        if ([] === $parameters) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $type = $parameters[0]->getType();

        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertTrue(is_a($exceptionClass, $type->getName(), true));
    }

    /** @param class-string<ExceptionProblemsInterface> $mapperClass */
    #[DataProvider('mapperClasses')]
    public function testNoRowIsShadowedByAnEarlierRowInItsMapper(string $mapperClass): void
    {
        $exceptionClasses = array_keys((new $mapperClass())->problems());
        self::assertNotSame([], $exceptionClasses);

        $earlierClasses = [];
        foreach ($exceptionClasses as $exceptionClass) {
            foreach ($earlierClasses as $earlierClass) {
                self::assertFalse(
                    is_a($exceptionClass, $earlierClass, true),
                    sprintf('%s is shadowed by %s in %s.', $exceptionClass, $earlierClass, $mapperClass),
                );
            }
            $earlierClasses[] = $exceptionClass;
        }
    }

    public function testNoTwoMappersClaimTheSameException(): void
    {
        $claims = [];
        foreach (self::mapperClassNames() as $mapperClass) {
            foreach (array_keys((new $mapperClass())->problems()) as $exceptionClass) {
                $claims[] = [$exceptionClass, $mapperClass];
            }
        }

        foreach ($claims as [$exceptionClass, $mapperClass]) {
            foreach ($claims as [$otherClass, $otherMapperClass]) {
                if ($mapperClass === $otherMapperClass) {
                    continue;
                }
                self::assertFalse(
                    is_a($exceptionClass, $otherClass, true),
                    sprintf(
                        '%s (%s) is claimed by %s (%s).',
                        $exceptionClass,
                        $mapperClass,
                        $otherClass,
                        $otherMapperClass,
                    ),
                );
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: \Closure}> */
    public static function closureRows(): iterable
    {
        foreach (self::mapperClassNames() as $mapperClass) {
            foreach ((new $mapperClass())->problems() as $exceptionClass => $row) {
                if ($row instanceof \Closure) {
                    yield $mapperClass . ' ' . $exceptionClass => [$exceptionClass, $row];
                }
            }
        }
    }

    /** @return iterable<string, array{0: class-string<ExceptionProblemsInterface>}> */
    public static function mapperClasses(): iterable
    {
        foreach (self::mapperClassNames() as $mapperClass) {
            yield $mapperClass => [$mapperClass];
        }
    }

    /** @return list<class-string<ExceptionProblemsInterface>> */
    private static function mapperClassNames(): array
    {
        $directory = dirname(__DIR__, 4) . '/src/Http/Problem/ExceptionProblems';
        $mapperClasses = [];
        foreach (glob($directory . '/*Problems.php') ?: [] as $file) {
            $mapperClass = 'App\\Http\\Problem\\ExceptionProblems\\' . basename($file, '.php');
            if (is_a($mapperClass, ExceptionProblemsInterface::class, true)) {
                $mapperClasses[] = $mapperClass;
            }
        }

        return $mapperClasses;
    }
}
