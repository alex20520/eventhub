<?php

declare(strict_types=1);

namespace EventHub\Property;

final class RublePriceProperty
{
    public static function description(): array
    {
        return [
            'PROPERTY_TYPE' => 'N', 'USER_TYPE' => 'EventHubRublePrice', 'DESCRIPTION' => 'EventHub: цена в рублях',
            'GetPropertyFieldHtml' => [self::class, 'render'],
            'CheckFields' => [self::class, 'checkFields'],
            'ConvertToDB' => [self::class, 'convertToDb'],
        ];
    }

    public static function currencyDescription(): array
    {
        return [
            'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubCurrency', 'DESCRIPTION' => 'EventHub: валюта',
            'GetPropertyFieldHtml' => [self::class, 'renderCurrency'],
        ];
    }

    public static function renderCurrency(array $property, array $value, array $control): string
    {
        $current = strtoupper(trim((string) ($value['VALUE'] ?? '')));
        $rubles = $current === '' || $current === 'RUB' || preg_match('/^(?:руб\.?|₽)$/iu', $current);
        $html = '<select aria-label="Валюта" name="'.htmlspecialchars($control['VALUE'], ENT_QUOTES, 'UTF-8').'">';
        $html .= '<option value="RUB"'.($rubles ? ' selected' : '').'>Российский рубль (₽)</option>';
        if (!$rubles) {
            $escaped = htmlspecialchars($current, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= '<option value="'.$escaped.'" selected>'.$escaped.'</option>';
        }

        return $html.'</select>';
    }

    public static function render(array $property, array $value, array $control): string
    {
        $raw = $value['VALUE'] ?? '';
        if (is_array($raw)) {
            $rubles = (string) ($raw['rubles'] ?? '');
        } else {
            $minor = (string) $raw;
            $rubles = $minor === '' ? '' : (string) intdiv((int) $minor, 100);
            if ((int) $minor % 100 !== 0) {
                $rubles .= '.'.str_pad((string) ((int) $minor % 100), 2, '0', STR_PAD_LEFT);
            }
        }

        return '<input type="number" step="1" min="0" aria-label="Цена в рублях" name="'
            .htmlspecialchars($control['VALUE'], ENT_QUOTES, 'UTF-8').'[rubles]" value="'
            .htmlspecialchars($rubles, ENT_QUOTES, 'UTF-8').'"> ₽';
    }

    public static function checkFields(array $property, array $value): array
    {
        $raw = $value['VALUE'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $rubles = $raw['rubles'] ?? null;
        return is_string($rubles) && ($rubles === '' || preg_match('/^[0-9]+$/D', $rubles))
            ? [] : ['Укажите цену в целых рублях.'];
    }

    public static function convertToDb(array $property, array $value): array
    {
        if (is_array($value['VALUE'] ?? null)) {
            if (self::checkFields($property, $value) !== []) {
                throw new \UnexpectedValueException('Укажите цену в целых рублях.');
            }
            $rubles = $value['VALUE']['rubles'];
            $value['VALUE'] = $rubles === '' ? '' : (ltrim($rubles.'00', '0') ?: '0');
        }

        return $value;
    }
}
