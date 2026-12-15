<?php

declare(strict_types=1);

namespace Tests;

use App\AI\Persona;
use PHPUnit\Framework\TestCase;

class PersonaTest extends TestCase
{
    public function testAllPersonasHavePrompts(): void
    {
        foreach (Persona::all() as $p) {
            $prompt = Persona::systemPrompt($p);
            $this->assertStringContainsString('['.$p.']', $prompt);
            $this->assertStringContainsString('English', $prompt);
            $this->assertNotEmpty($prompt);
        }
    }

    public function testAlphaBetaGammaDistinct(): void
    {
        $this->assertNotSame(Persona::systemPrompt(Persona::ALPHA), Persona::systemPrompt(Persona::BETA));
        $this->assertNotSame(Persona::systemPrompt(Persona::GAMMA), Persona::systemPrompt(Persona::MODERATOR));
    }

    public function testDefaultIsModerator(): void
    {
        $this->assertSame(Persona::systemPrompt('UNKNOWN'), Persona::systemPrompt(Persona::MODERATOR));
    }
}
