<?php

declare(strict_types=1);

namespace App\Tests\CoverageMap;

/** phpunit.dist.xml narrowed to a selection of tests: ParaTest itself takes a single path. */
final readonly class RunConfiguration
{
    public const string FILE = 'phpunit.infection.xml';

    public function __construct(private string $backendDirectory)
    {
    }

    /**
     * @param list<string> $tests   every test when empty
     * @param list<string> $sources the src files to cover, all of src when empty
     */
    public function write(array $tests, array $sources): void
    {
        $configuration = new \DOMDocument();
        $configuration->load($this->backendDirectory . '/phpunit.dist.xml');
        $this->replaceContent($configuration, 'testsuite', $tests);
        $this->replaceContent($configuration, 'include', $sources);
        $configuration->save($this->backendDirectory . '/' . self::FILE);
    }

    /** @param list<string> $files */
    private function replaceContent(\DOMDocument $configuration, string $tag, array $files): void
    {
        $element = $configuration->getElementsByTagName($tag)->item(0);
        if ($files === [] || $element === null) {
            return;
        }
        $element->textContent = '';
        foreach ($files as $file) {
            $element->appendChild($configuration->createElement('file', $file));
        }
    }
}
