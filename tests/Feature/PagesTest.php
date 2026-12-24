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
}
