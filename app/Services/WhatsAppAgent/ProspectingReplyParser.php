<?php

namespace App\Services\WhatsAppAgent;

final class ProspectingReplyParser
{
    /**
     * @return array{handoff:bool,products:list<string>,summary:?string,message:string}
     */
    public function parse(string $content): array
    {
        $products = [];
        $summary = null;

        if (preg_match('/\[\[HANDOFF_PRODUCTS:\s*(.*?)\]\]/is', $content, $m)) {
            $products = collect(preg_split('/[|;,]+/', $m[1]) ?: [])
                ->map(fn (string $v): string => trim($v))
                ->filter()
                ->values()
                ->all();
            $content = str_replace($m[0], '', $content);
        }

        if (preg_match('/\[\[HANDOFF_SUMMARY:\s*(.*?)\]\]/is', $content, $m)) {
            $summary = trim($m[1]) ?: null;
            $content = str_replace($m[0], '', $content);
        }

        // Also strip any stray markers.
        $content = preg_replace('/\[\[HANDOFF[^\]]*\]\]/i', '', $content) ?? $content;
        $content = trim($content);

        $handoff = $products !== [] && $this->looksLikePassover($content);

        return [
            'handoff' => $handoff,
            'products' => $products,
            'summary' => $summary,
            'message' => $content,
        ];
    }

    private function looksLikePassover(string $content): bool
    {
        $normalized = mb_strtolower($content);

        return str_contains($normalized, 'iris');
    }
}
