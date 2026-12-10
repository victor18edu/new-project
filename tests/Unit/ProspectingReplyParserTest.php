<?php

namespace Tests\Unit;

use App\Services\WhatsAppAgent\ProspectingReplyParser;
use PHPUnit\Framework\TestCase;

class ProspectingReplyParserTest extends TestCase
{
    public function test_parses_handoff_with_products_and_summary(): void
    {
        $parser = new ProspectingReplyParser();

        $result = $parser->parse("Espera só um instante que vou te passar para a Iris.\n[[HANDOFF_PRODUCTS: Site Estatico | Loja Virtual]]\n[[HANDOFF_SUMMARY: cliente quer site e loja]]");

        $this->assertTrue($result['handoff']);
        $this->assertSame(['Site Estatico', 'Loja Virtual'], $result['products']);
        $this->assertSame('cliente quer site e loja', $result['summary']);
        $this->assertSame('Espera só um instante que vou te passar para a Iris.', $result['message']);
    }

    public function test_without_marker_is_not_handoff(): void
    {
        $parser = new ProspectingReplyParser();

        $result = $parser->parse('Qual desses serviços você quer conhecer melhor?');

        $this->assertFalse($result['handoff']);
        $this->assertSame([], $result['products']);
        $this->assertNull($result['summary']);
        $this->assertSame('Qual desses serviços você quer conhecer melhor?', $result['message']);
    }
}
