<?php

namespace TomAtom\JoditBundle\Tests\Form;

use PHPUnit\Framework\TestCase;
use TomAtom\JoditBundle\Form\Type\JoditType;

class JoditTypeMergeTest extends TestCase
{
    public function testObjectsAreMergedAndListsReplaced(): void
    {
        self::assertSame(
            ['buttons' => ['bold'], 'controls' => ['paragraph' => ['list' => ['h1' => 'H', 'p' => 'P']], 'font' => true], 'minHeight' => 50],
            JoditType::merge(
                ['buttons' => ['source', 'bold', 'italic'], 'controls' => ['paragraph' => ['list' => ['h1' => 'H']], 'font' => true], 'minHeight' => 300],
                ['buttons' => ['bold'], 'controls' => ['paragraph' => ['list' => ['p' => 'P']]], 'minHeight' => 50]
            )
        );
    }
}
