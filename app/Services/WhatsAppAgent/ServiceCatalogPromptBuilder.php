<?php

namespace App\Services\WhatsAppAgent;

use App\Models\Service;
use Illuminate\Support\Collection;

class ServiceCatalogPromptBuilder
{
    public function build(): string
    {
        $services = Service::query()
            ->where('is_active', true)
            ->with('category:id,name')
            ->orderBy('name')
            ->get(['id', 'category_id', 'name', 'description', 'base_price', 'pricing_type']);

        return $this->render($services);
    }

    /**
     * @param  iterable<int, Service|array<string, mixed>|object>  $services
     */
    public function render(iterable $services): string
    {
        $services = $services instanceof Collection ? $services : collect($services);

        $lines = [
            '# CATÁLOGO DE PRODUTOS/SERVIÇOS CADASTRADOS (FONTE DE VERDADE)',
            'Use SOMENTE os itens abaixo para falar sobre produtos, serviços, preços e condições.',
            'Responda estritamente com os dados cadastrados (nome, categoria, descrição, preço e tipo). Não acrescente benefícios, funcionalidades, exemplos, prazos, comparações, tecnologias ou promessas que não estejam no cadastro.',
            'Não mencione nem sugira serviços que não estejam neste catálogo.',
            'Se o cliente pedir algo que não esteja neste catálogo, diga claramente que não tem essa informação no sistema e ofereça encaminhar para um atendente humano.',
            'Nunca invente serviços, preços, prazos, resultados, funcionalidades ou condições.',
            '',
        ];

        if ($services->isEmpty()) {
            $lines[] = 'Nenhum produto/serviço cadastrado no sistema no momento.';
            $lines[] = 'Responda apenas que não há serviços cadastrados no momento e ofereça atendente humano. Não invente serviços ou preços.';

            return implode("\n", $lines);
        }

        foreach ($services as $service) {
            $name = trim((string) data_get($service, 'name', ''));
            if ($name === '') {
                continue;
            }

            $category = trim((string) data_get($service, 'category.name', ''));
            $description = trim((string) data_get($service, 'description', ''));
            $price = data_get($service, 'base_price');
            $pricingType = (string) data_get($service, 'pricing_type', '');

            $parts = ["- {$name}"];

            if ($category !== '') {
                $parts[] = "Categoria: {$category}";
            }

            $parts[] = 'Tipo: '.$this->pricingLabel($pricingType);
            $parts[] = 'Preço: '.$this->formatPrice($price);

            if ($description !== '') {
                $parts[] = 'Descrição: '.$this->oneLine($description);
            }

            $lines[] = implode(' | ', $parts);
        }

        return implode("\n", $lines);
    }

    private function pricingLabel(string $type): string
    {
        return match ($type) {
            'monthly' => 'Mensal',
            'hourly' => 'Por hora',
            'one_off' => 'Pagamento único',
            default => $type !== '' ? $type : 'Não informado',
        };
    }

    private function formatPrice(mixed $price): string
    {
        if ($price === null || $price === '') {
            return 'não informado';
        }

        if (! is_numeric($price)) {
            return 'não informado';
        }

        return 'R$ '.number_format((float) $price, 2, ',', '.');
    }

    private function oneLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
}