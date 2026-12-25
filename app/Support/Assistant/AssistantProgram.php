<?php

namespace App\Support\Assistant;

use RuntimeException;
use ZipArchive;

/**
 * The file that a person drops into Claude on a computer, a "desktop extension": https://claude.com/docs/connectors/building/mcpb
 * With it Claude reaches a system that is open only on this computer. The key is never in it: Claude asks for the key and keeps it among its secrets.
 */
class AssistantProgram
{
    public const FILE = 'ceng-komekci.mcpb';

    /** @return string the file itself */
    public static function pack(string $address): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mcpb');
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The file for the assistant cannot be written.');
            }
            $zip->addFromString('manifest.json', json_encode(self::manifest($address), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $zip->addFromString('server/index.js', file_get_contents(resource_path('assistant/index.js')));
            $zip->addFromString('icon.png', file_get_contents(public_path('img/icon.png')));
            $zip->close();

            return file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    private static function manifest(string $address): array
    {
        return [
            'manifest_version' => '0.3', 'name' => 'ceng-tikinti', 'display_name' => 'CENG tikinti sistemi', 'version' => Mcp::PROGRAM,
            'description' => 'Layihələr, anbar, satınalma, borclar və tapşırıqlar haqqında suallara tikinti sistemindən cavab verir. Yalnız oxuyur, heç nəyi dəyişmir.',
            'author' => ['name' => 'CENG'], 'icon' => 'icon.png',
            'server' => ['type' => 'node', 'entry_point' => 'server/index.js', 'mcp_config' => [
                'command' => 'node', 'args' => ['${__dirname}/server/index.js'], 'env' => ['ADDRESS' => '${user_config.address}', 'API_KEY' => '${user_config.api_key}'],
            ]],
            // What may be asked depends on the person, so Claude has to ask the system itself.
            'tools_generated' => true,
            'user_config' => [
                'address' => ['type' => 'string', 'title' => 'Sistemin ünvanı', 'description' => 'Brauzerdə sistemi açdığınız ünvan.', 'default' => $address, 'required' => true],
                'api_key' => ['type' => 'string', 'title' => 'Açar', 'description' => 'Sistemdə “Səsli köməkçi” səhifəsində yaratdığınız açar.', 'sensitive' => true, 'required' => true],
            ],
            'compatibility' => ['platforms' => ['win32', 'darwin'], 'runtimes' => ['node' => '>=18.0.0']],
        ];
    }
}
