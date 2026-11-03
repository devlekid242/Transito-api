<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\SiteContentBlockType;
use App\Entity\SiteSettingKey;

final class SiteContentPayloadValidator
{
    private const ASSET_PATHS = [
        '/brand/logo-symbole-plein.png',
        '/brand/logo-full-trans.png',
        '/brand/logo-full-plein.png',
        '/brand/mtn-momo-logo.png',
        '/brand/airtel-money-logo.png',
    ];

    /** @return array<string, list<string>> */
    public function validateBlock(SiteContentBlockType $type, mixed $payload): array
    {
        if (!is_array($payload) || array_is_list($payload)) {
            return ['payload' => ['Le contenu doit être un objet JSON.']];
        }

        $errors = [];
        $schema = match ($type) {
            SiteContentBlockType::HERO => [
                'required' => ['title' => 120],
                'optional' => ['description' => 500, 'imageUrl' => 500, 'imageAlt' => 180, 'ctaLabel' => 80, 'ctaUrl' => 500],
            ],
            SiteContentBlockType::TEXT => [
                'required' => ['body' => 5000],
                'optional' => ['title' => 120],
            ],
            SiteContentBlockType::CTA => [
                'required' => ['title' => 120, 'label' => 80, 'url' => 500],
                'optional' => ['body' => 500],
            ],
            SiteContentBlockType::IMAGE => [
                'required' => ['imageUrl' => 500, 'alt' => 180],
                'optional' => [],
            ],
            SiteContentBlockType::STEPS => [
                'required' => [],
                'optional' => ['title' => 120],
            ],
            SiteContentBlockType::FEATURES => [
                'required' => [],
                'optional' => ['title' => 120],
            ],
            SiteContentBlockType::LINK_LIST => [
                'required' => ['title' => 120],
                'optional' => [],
            ],
        };
        $allowed = array_merge(
            array_keys($schema['required']),
            array_keys($schema['optional']),
            in_array($type, [SiteContentBlockType::STEPS, SiteContentBlockType::FEATURES], true) ? ['items'] : [],
            $type === SiteContentBlockType::LINK_LIST ? ['links'] : [],
        );
        foreach ($payload as $key => $value) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                $errors['payload'][] = 'Le contenu contient un champ non autorisé.';
                continue;
            }
            if (is_string($value)) {
                $this->validateText($value, sprintf('payload.%s', $key), $errors);
            }
        }

        foreach ($schema['required'] as $field => $maxLength) {
            $value = $payload[$field] ?? null;
            if (!is_string($value) || trim($value) === '') {
                $errors['payload.' . $field][] = 'Ce champ est obligatoire.';
            } elseif (mb_strlen($value) > $maxLength) {
                $errors['payload.' . $field][] = sprintf('Ce champ ne peut pas dépasser %d caractères.', $maxLength);
            }
        }
        foreach ($schema['optional'] as $field => $maxLength) {
            $value = $payload[$field] ?? null;
            if ($value !== null && (!is_string($value) || mb_strlen($value) > $maxLength)) {
                $errors['payload.' . $field][] = sprintf('Ce champ doit être du texte de %d caractères maximum.', $maxLength);
            }
        }

        foreach (['url', 'ctaUrl'] as $field) {
            if (isset($payload[$field]) && is_string($payload[$field]) && !$this->isHttpUrl($payload[$field])) {
                $errors['payload.' . $field][] = 'Seules les URL http ou https sont autorisées.';
            }
        }
        foreach (['imageUrl'] as $field) {
            if (isset($payload[$field]) && is_string($payload[$field]) && !$this->isMediaReference($payload[$field])) {
                $errors['payload.' . $field][] = 'La référence média doit être une URL https ou un asset autorisé.';
            }
        }
        if (isset($payload['items'])) {
            $this->validateItems($payload['items'], $type === SiteContentBlockType::STEPS ? 'steps' : 'features', $errors);
        }
        if (isset($payload['links'])) {
            $this->validateLinks($payload['links'], $errors);
        }
        if ($type === SiteContentBlockType::STEPS && !isset($payload['items'])) {
            $errors['payload.items'][] = 'La liste des étapes est obligatoire.';
        }
        if ($type === SiteContentBlockType::FEATURES && !isset($payload['items'])) {
            $errors['payload.items'][] = 'La liste des éléments est obligatoire.';
        }
        if ($type === SiteContentBlockType::LINK_LIST && !isset($payload['links'])) {
            $errors['payload.links'][] = 'La liste des liens est obligatoire.';
        }

        return $errors;
    }

    /** @return array<string, list<string>> */
    public function validateSetting(SiteSettingKey $key, mixed $value): array
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 500) {
            return ['value' => ['La valeur doit contenir entre 1 et 500 caractères.']];
        }
        $errors = [];
        $this->validateText($value, 'value', $errors);
        if (str_ends_with($key->value, '_url') && !$this->isHttpUrl($value)) {
            $errors['value'][] = 'Seules les URL http ou https sont autorisées.';
        }
        if ($key === SiteSettingKey::CONTACT_EMAIL && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $errors['value'][] = 'Veuillez saisir une adresse email valide.';
        }

        return $errors;
    }

    private function validateItems(mixed $items, string $kind, array &$errors): void
    {
        $min = $kind === 'steps' ? 1 : 1;
        $max = $kind === 'steps' ? 10 : 8;
        if (!is_array($items) || !array_is_list($items) || count($items) < $min || count($items) > $max) {
            $errors['payload.items'][] = sprintf('La liste doit contenir entre %d et %d éléments.', $min, $max);
            return;
        }
        foreach ($items as $index => $item) {
            if (!is_array($item) || array_is_list($item)) {
                $errors[sprintf('payload.items.%d', $index)][] = 'Chaque élément doit être un objet.';
                continue;
            }
            $allowed = $kind === 'steps' ? ['title' => 120, 'description' => 500] : ['title' => 100, 'description' => 300];
            if (array_diff(array_keys($item), array_keys($allowed)) !== []) {
                $errors[sprintf('payload.items.%d', $index)][] = 'L’élément contient un champ non autorisé.';
            }
            foreach ($allowed as $field => $maxLength) {
                $text = $item[$field] ?? null;
                if (!is_string($text) || trim($text) === '' || mb_strlen($text) > $maxLength) {
                    $errors[sprintf('payload.items.%d.%s', $index, $field)][] = sprintf('Ce champ est obligatoire (maximum %d caractères).', $maxLength);
                    continue;
                }
                $this->validateText($text, sprintf('payload.items.%d.%s', $index, $field), $errors);
            }
        }
    }

    private function validateLinks(mixed $links, array &$errors): void
    {
        if (!is_array($links) || !array_is_list($links) || count($links) < 1 || count($links) > 20) {
            $errors['payload.links'][] = 'La liste doit contenir entre 1 et 20 liens.';
            return;
        }
        foreach ($links as $index => $link) {
            if (!is_array($link) || array_is_list($link) || array_diff(array_keys($link), ['label', 'url']) !== []) {
                $errors[sprintf('payload.links.%d', $index)][] = 'Chaque lien doit contenir uniquement un libellé et une URL.';
                continue;
            }
            $label = $link['label'] ?? null;
            $url = $link['url'] ?? null;
            if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 80) {
                $errors[sprintf('payload.links.%d.label', $index)][] = 'Le libellé est obligatoire (80 caractères maximum).';
            } else {
                $this->validateText($label, sprintf('payload.links.%d.label', $index), $errors);
            }
            if (!is_string($url) || !$this->isHttpUrl($url)) {
                $errors[sprintf('payload.links.%d.url', $index)][] = 'Seules les URL http ou https sont autorisées.';
            }
        }
    }

    private function validateText(string $text, string $field, array &$errors): void
    {
        if (str_contains($text, '<') || str_contains($text, '>')) {
            $errors[$field][] = 'Les balises HTML ne sont pas autorisées.';
        }
    }

    private function isMediaReference(string $value): bool
    {
        return in_array($value, self::ASSET_PATHS, true) || $this->isHttpUrl($value, true);
    }

    private function isHttpUrl(string $value, bool $httpsOnly = false): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        return $httpsOnly ? $scheme === 'https' : in_array($scheme, ['http', 'https'], true);
    }
}
