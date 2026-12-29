<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PagesTest extends TestCase
{
    /** A shared part takes a setting that was not given from the page around it. A loop variable of the same name then fills in a field that nobody has typed in. */
    public function test_no_page_has_a_variable_named_like_a_setting_of_a_part_it_uses(): void
    {
        $found = $used = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $page = $file->getContents();
            preg_match_all("/@include\('partials\.(\w+)'.*/", $page, $parts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($parts as [[$call, $at], [$part]]) {
                preg_match_all('/\$(\w+)\s*\?\?|(?:isset|empty)\(\$(\w+)\)/', File::get(resource_path("views/partials/{$part}.blade.php")), $settings);
                preg_match_all('/\bas\s+([^()]+)\)/', substr($page, 0, $at), $loops);
                preg_match_all('/\$(\w+)/', implode(' ', $loops[1]), $variables);
                preg_match_all("/'(\w+)' =>/", $call, $given);
                $used[$part] = true;
                foreach (array_diff(array_intersect(array_unique([...$settings[1], ...$settings[2]]), $variables[1]), $given[1], ['']) as $name) {
                    $found[] = "{$file->getRelativePathname()}: \${$name} in partials.{$part}";
                }
            }
        }
        $this->assertArrayHasKey('input', $used);
        $this->assertSame([], array_values(array_unique($found)));
    }

    /** The name of a file has no spaces. Only the browser can say how wide a page is, so this only keeps the rule from getting lost: with it none of 1055 pages is wider than 360 px. */
    public function test_a_long_word_breaks_at_the_edge_of_a_phone(): void
    {
        $this->assertStringContainsString('main{overflow-wrap:break-word}.head>*,.sums>div{min-width:0}', File::get(public_path('css/app.css')));
        // A group of ticks is a fieldset, and a browser makes that as wide as its longest word.
        $this->assertMatchesRegularExpression('/fieldset\{[^}]*min-width:0\}.*\.check\{[^}]*overflow-wrap:anywhere\}/s', File::get(public_path('css/app.css')));
    }
}
