<?php

namespace Tests\Unit;

use App\Models\Service;
use App\Models\ServiceCategory;
use App\Services\WhatsAppAgent\ServiceCatalogPromptBuilder;
use PHPUnit\Framework\TestCase;

class ServiceCatalogPromptBuilderTest extends TestCase
{
    public function test_render_lists_active_catalog_items_with_registered_fields(): void
    {
        $category = new ServiceCategory(['name' => 'Desenvolvimento']);

        $service = new Service([
            'name' => 'Criação de Site',
            'description' => "Site institucional\nresponsivo",
            'base_price' => 2500,
            'pricing_type' => 'one_off',
        ]);
        $service->setRelation('category', $category);

        $builder = new ServiceCatalogPromptBuilder();
        $text = $builder->render([$service]);

        $this->assertStringContainsString('Criação de Site', $text);
        $this->assertStringContainsString('Categoria: Desenvolvimento', $text);
        $this->assertStringContainsString('Tipo: Pagamento único', $text);
        $this->assertStringContainsString('Preço: R$ 2.500,00', $text);
        $this->assertStringContainsString('Descrição: Site institucional responsivo', $text);
    }

    public function test_render_includes_anti_hallucination_rule(): void
    {
        $builder = new ServiceCatalogPromptBuilder();

        $text = $builder->render([]);

        $this->assertStringContainsString('CATÁLOGO DE PRODUTOS/SERVIÇOS CADASTRADOS (FONTE DE VERDADE)', $text);
        $this->assertStringContainsString('Use SOMENTE os itens abaixo', $text);
        $this->assertStringContainsString('Nunca invente', $text);
        $this->assertStringContainsString('não tem essa informação no sistema', $text);
        $this->assertStringContainsString('Não mencione nem sugira serviços que não estejam neste catálogo.', $text);
    }

    public function test_render_when_empty_returns_no_inventory_message(): void
    {
        $builder = new ServiceCatalogPromptBuilder();

        $text = $builder->render([]);

        $this->assertStringContainsString('Nenhum produto/serviço cadastrado no sistema no momento.', $text);
        $this->assertStringContainsString('não há serviços cadastrados no momento', $text);
        $this->assertStringContainsString('Não invente serviços ou preços.', $text);
    }
}