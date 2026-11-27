<?php

declare(strict_types=1);

/** HTTP acceptance helper; submits successful controls of the real CMS form. */
final class AdminFormClient
{
    private string $cookie;

    public function __construct(private readonly int $blockId)
    {
        $this->cookie = tempnam(sys_get_temp_dir(), 'programme-ui-');
        $page = $this->request('/bitrix/admin/login.php');
        $xpath = self::document($page);
        $sessid = $xpath->evaluate('string(//input[@name="sessid"]/@value)');
        $this->request('/bitrix/admin/login.php', [
            ['AUTH_FORM', 'Y'], ['TYPE', 'AUTH'], ['sessid', $sessid], ['Login', '1'],
            ['USER_LOGIN', getenv('BITRIX_ORGANIZER_LOGIN') ?: 'organizer'],
            ['USER_PASSWORD', getenv('BITRIX_ORGANIZER_PASSWORD') ?: 'EventHub-organizer-2026!'],
        ]);
    }

    public function __destruct()
    {
        @unlink($this->cookie);
    }

    public function url(int $id): string
    {
        return '/bitrix/admin/iblock_element_edit.php?'.http_build_query([
            'lang' => 'ru', 'type' => 'eventhub', 'IBLOCK_ID' => $this->blockId, 'ID' => $id,
        ]);
    }

    public function page(int $id): string
    {
        $page = $this->request($this->url($id));
        if (self::document($page)->query('//form[@id="form_element_'.$this->blockId.'_form"]')->length !== 1) {
            throw new RuntimeException('Organizer cannot open the event form');
        }

        return $page;
    }

    /** @return list<array{string, string}> */
    public function fields(int $id): array
    {
        return self::parseFields($this->page($id), $this->blockId);
    }

    /** @return list<array{string, string}> */
    public static function parseFields(string $page, int $blockId): array
    {
        $xpath = self::document($page);
        $fields = [];
        $query = '//form[@id="form_element_'.$blockId.'_form"]';
        if ($xpath->query($query)->length !== 1) {
            throw new RuntimeException('Element edit form not found');
        }
        foreach ($xpath->query($query.'//*[self::input or self::textarea or self::select][@name][not(@disabled)][not(ancestor::template)]') as $node) {
            $type = strtolower($node->getAttribute('type'));
            if (in_array($type, ['submit', 'button', 'image', 'reset', 'file'], true)
                || (in_array($type, ['checkbox', 'radio'], true) && !$node->hasAttribute('checked'))) {
                continue;
            }
            $name = $node->getAttribute('name');
            if ($node->tagName === 'select') {
                $options = $xpath->query('.//option[@selected][not(@disabled)]', $node);
                if ($options->length === 0) {
                    $options = $xpath->query('(.//option[not(@disabled)])[1]', $node);
                }
                foreach ($options as $option) {
                    $fields[] = [$name, $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent];
                }
            } else {
                $fields[] = [$name, $node->tagName === 'textarea' ? $node->textContent : $node->getAttribute('value')];
            }
        }

        return $fields;
    }

    public function submit(int $id, array $fields): string
    {
        $fields[] = ['apply', 'Y'];

        return $this->request($this->url($id), $fields);
    }

    public function withProperties(int $id, array $changes): array
    {
        $fields = $this->fields($id);
        foreach ($changes as $code => $value) {
            $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $this->blockId, 'CODE' => $code])->Fetch();
            if (!$property) {
                throw new RuntimeException('Missing property '.$code);
            }
            $prefix = 'PROP['.$property['ID'].'][';
            $controls = array_values(array_filter($fields, static fn (array $field): bool => str_starts_with($field[0], $prefix)));
            if ($controls === []) {
                throw new RuntimeException('No editable control for '.$code);
            }
            $name = $controls[0][0];
            $fields = array_values(array_filter($fields, static fn (array $field): bool => !str_starts_with($field[0], $prefix)));
            $append = static function (string $name, mixed $value) use (&$append, &$fields): void {
                if (is_array($value)) {
                    foreach ($value as $key => $nested) {
                        $append($name.'['.$key.']', $nested);
                    }
                } else {
                    $fields[] = [$name, (string) $value];
                }
            };
            $append($name, $value);
        }

        return $fields;
    }

    public function withProgramme(int $id, ?array $items): array
    {
        $editor = [
            'state' => $items === null ? 'null' : 'items',
            'editorVersion' => '1', 'count' => (string) count($items ?? []),
        ];
        foreach ($items ?? [] as $item) {
            $row = [
                'id' => $item['id'], 'startsAt' => $item['startsAt'],
                'enPresent' => array_key_exists('en', $item['translations']) ? '1' : '0',
            ];
            foreach (['ru', 'en'] as $locale) {
                foreach (['title', 'description'] as $field) {
                    $value = $item['translations'][$locale][$field] ?? null;
                    $row[$locale][$field] = $value ?? '';
                    if ($locale === 'en' || $field === 'description') {
                        $row[$locale][$field.'Inherit'] = $value === null ? '1' : '0';
                    }
                }
            }
            $editor['items'][] = $row;
        }
        $editor['complete'] = '1';

        $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $this->blockId, 'CODE' => 'PROGRAMME_ITEMS'])->Fetch();
        if (!$property) {
            throw new RuntimeException('Missing property PROGRAMME_ITEMS');
        }

        $propertyPrefix = 'PROP['.$property['ID'].'][';
        $fields = array_values(array_filter(
            $this->fields($id),
            static fn (array $field): bool => !str_starts_with($field[0], $propertyPrefix),
        ));
        $pairs = [];
        $append = static function (string $name, mixed $value) use (&$append, &$pairs): void {
            if (is_array($value)) {
                foreach ($value as $key => $nested) {
                    $append($name.'['.$key.']', $nested);
                }

                return;
            }
            $pairs[] = [$name, (string) $value];
        };
        $append('PROP['.$property['ID'].'][n0][VALUE]', $editor);

        return array_merge($fields, $pairs);
    }

    public function request(string $path, ?array $fields = null): string
    {
        $curl = curl_init('http://127.0.0.1'.$path);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEFILE => $this->cookie,
            CURLOPT_COOKIEJAR => $this->cookie,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
        ];
        if ($fields !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = implode('&', array_map(
                static fn (array $field): string => rawurlencode($field[0]).'='.rawurlencode($field[1]),
                $fields,
            ));
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        if ($body === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('CMS HTTP request failed: '.curl_error($curl).' status='.curl_getinfo($curl, CURLINFO_RESPONSE_CODE));
        }

        return $body;
    }

    public static function document(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
