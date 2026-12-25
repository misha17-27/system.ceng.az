<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\DailyReport;
use App\Models\SiteVisit;
use App\Models\User;
use GdImage;
use Illuminate\Validation\ValidationException;

/** Makes a photo from a phone small enough to keep, and to open on a building site. */
class Photo
{
    public const SIDE = 1920;

    private const QUALITY = 80;

    /** In an album a photo is some 160 points wide, and a phone draws a point with two or three pixels. */
    public const TILE = 480;

    private const TILE_QUALITY = 70;

    /** More than this does not fit into memory. Phones stay far below it. */
    private const PIXELS = 64_000_000;

    /**
     * JPEG turned the right way up, without the hidden data of the phone (the place among them).
     * Null if the file is not a photo that can be opened.
     */
    public static function shrink(string $path): ?string
    {
        [$width, $height, $type] = @getimagesize($path) ?: [0, 0, 0];
        if ($width < 1 || $height < 1 || $width * $height > self::PIXELS || ! in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return null;
        }
        self::makeRoom();
        $photo = $type === IMAGETYPE_JPEG ? @imagecreatefromjpeg($path) : @imagecreatefrompng($path);
        if (! $photo) {
            return null;
        }
        $ratio = min(1, self::SIDE / max($width, $height));
        $small = imagecreatetruecolor(max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
        // A transparent picture gets a white background, because JPEG has none.
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $photo, 0, 0, 0, 0, imagesx($small), imagesy($small), $width, $height);
        unset($photo);
        $small = self::upright($small, $type === IMAGETYPE_JPEG ? self::orientation($path) : 1);
        imageinterlace($small, true);
        ob_start();
        imagejpeg($small, null, self::QUALITY);

        return ob_get_clean();
    }

    /** The same photo for an album, more than ten times lighter. Null if it cannot be opened. */
    public static function tile(string $content): ?string
    {
        $photo = @imagecreatefromstring($content);
        if (! $photo) {
            return null;
        }
        $ratio = min(1, self::TILE / max(imagesx($photo), imagesy($photo)));
        $small = imagescale($photo, max(1, (int) round(imagesx($photo) * $ratio)), max(1, (int) round(imagesy($photo) * $ratio)), IMG_BICUBIC);
        ob_start();
        imagejpeg($small, null, self::TILE_QUALITY);

        return ob_get_clean();
    }

    /**
     * Keeps photos that have been made small. The same one sent twice, by a second press or by mistake, is kept once.
     *
     * @param  array<array{name: string, content: string}>  $photos
     * @param  string  $where  "in one report", for the refusal
     * @return int how many were new
     */
    public static function keep(DailyReport|SiteVisit $owner, User $user, array $photos, string $where): int
    {
        $known = $owner->attachments()->get()->map(fn (Attachment $file) => "{$file->size} {$file->original_name}")->all();
        $new = [];
        foreach ($photos as $photo) {
            $new[strlen($photo['content']).' '.$photo['name']] = $photo;
        }
        $new = array_diff_key($new, array_flip($known));
        if (count($known) + count($new) > $owner::PHOTOS) {
            throw ValidationException::withMessages(['photos' => "{$where} ən çox ".$owner::PHOTOS.' foto ola bilər. İndi '.count($known).' foto var, siz daha '.count($new).' seçmisiniz.']);
        }
        foreach ($new as $photo) {
            Attachment::keepPhoto($photo['content'], $photo['name'], $owner, $user);
        }

        return count($new);
    }

    /** A 48-megapixel photo needs about 200 MB for a moment. */
    private static function makeRoom(): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
    }

    /** A phone saves the picture as the sensor sees it, and writes next to it how to turn it. */
    private static function upright(GdImage $photo, int $orientation): GdImage
    {
        $turn = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        $photo = $turn ? imagerotate($photo, $turn, 0) : $photo;
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($photo, IMG_FLIP_HORIZONTAL);
        }

        return $photo;
    }

    /** Reads one number from the EXIF part of a JPEG. The exif extension is not everywhere, so it is done by hand. */
    private static function orientation(string $path): int
    {
        $data = (string) file_get_contents($path, length: 256 * 1024);
        for ($at = 2; $at + 4 <= strlen($data) && $data[$at] === "\xFF"; $at += 2 + $size) {
            $marker = ord($data[$at + 1]);
            $size = unpack('n', $data, $at + 2)[1];
            if ($marker === 0xDA) {
                break;
            }
            if ($marker !== 0xE1 || substr($data, $at + 4, 6) !== "Exif\0\0") {
                continue;
            }
            $tiff = substr($data, $at + 10, $size - 8);
            if (strlen($tiff) < 14) {
                break;
            }
            [$short, $long] = str_starts_with($tiff, 'II') ? ['v', 'V'] : ['n', 'N'];
            $start = unpack($long, $tiff, 4)[1];
            if ($start + 2 > strlen($tiff)) {
                break;
            }
            for ($entry = $start + 2, $left = unpack($short, $tiff, $start)[1]; $left > 0 && $entry + 12 <= strlen($tiff); $left--, $entry += 12) {
                if (unpack($short, $tiff, $entry)[1] === 0x0112) {
                    return unpack($short, $tiff, $entry + 8)[1];
                }
            }
            break;
        }

        return 1;
    }
}
