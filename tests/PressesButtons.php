<?php

namespace Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;

/** Presses a button of a page as a person does: whatever stands in its form goes along, and nothing that the page does not have. */
trait PressesButtons
{
    private function pageOf(TestResponse|string $page): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.(is_string($page) ? $page : $page->assertOk()->getContent()), LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    /**
     * @param  string  $button  what is written on it; "text#2" is the second one of them
     * @param  array<string, string|bool|null>  $typed  what somebody types, chooses or ticks before, by the name of the box ("rows[5]")
     * @param  bool  $looks  whether the answer is the page that comes up afterwards
     */
    protected function press(string $url, string $button, array $typed = [], bool $looks = false): TestResponse
    {
        [$text, $at] = array_pad(explode('#', $button), 2, 1);
        $path = $this->pageOf($this->get($url));
        $pressed = $path->query("//main//form//button[normalize-space(.)=\"{$text}\"]")->item($at - 1);
        $this->assertNotNull($pressed, "The page has no button \"{$text}\".");
        $form = $path->query('ancestor::form', $pressed)->item(0);
        $sent = [];
        foreach ($path->query('.//input[@name][not(@disabled)] | .//select[@name] | .//textarea[@name]', $form) as $box) {
            [$name, $type] = [$box->getAttribute('name'), $box->nodeName === 'input' ? $box->getAttribute('type') : $box->nodeName];
            $isAsked = array_key_exists($name, $typed);
            $value = match ($type) {
                'radio' => ($isAsked ? $typed[$name] === $box->getAttribute('value') : $box->hasAttribute('checked')) ? $box->getAttribute('value') : null,
                'checkbox' => (str_ends_with($name, '[]') ? in_array($box->getAttribute('value'), (array) ($typed[$name] ?? []), true) || ! $isAsked && $box->hasAttribute('checked') : ($typed[$name] ?? $box->hasAttribute('checked'))) ? $box->getAttribute('value') : null,
                'select' => $isAsked ? $this->option($path, $box, (string) $typed[$name]) : ($path->query('.//option[@selected]', $box)->item(0) ?? $path->query('.//option', $box)->item(0))->getAttribute('value'),
                default => $isAsked ? $typed[$name] : ($type === 'textarea' ? $box->textContent : $box->getAttribute('value')),
            };
            if ($value !== null) {
                $sent[] = [$name, $value];
            }
            $found[$name] = $type !== 'radio' || ($found[$name] ?? false) || ! $isAsked || $value !== null;
        }
        foreach ($typed as $name => $value) {
            $this->assertTrue($found[$name] ?? false, "The page has no box \"{$name}\" that takes ".json_encode($value, JSON_UNESCAPED_UNICODE).'.');
        }
        if ($pressed->hasAttribute('name')) {
            $sent[] = [$pressed->getAttribute('name'), $pressed->getAttribute('value')];
        }
        parse_str(implode('&', array_map(fn (array $pair) => urlencode($pair[0]).'='.urlencode($pair[1]), $sent)), $fields);
        if ($looks) {
            $this->followingRedirects();
        }
        [$action, $isGet] = [$form->getAttribute('action'), strtolower($form->getAttribute('method')) !== 'post'];

        return $isGet ? $this->get(strtok($action, '?').'?'.http_build_query($fields)) : $this->from($url)->post($action, $fields);
    }

    private function option(DOMXPath $path, DOMElement $select, string $value): string
    {
        foreach ($path->query('.//option', $select) as $option) {
            if ($option->getAttribute('value') === $value) {
                return $value;
            }
        }
        $this->fail("The list \"{$select->getAttribute('name')}\" does not have \"{$value}\".");
    }
}
