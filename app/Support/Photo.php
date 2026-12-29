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

    /** How long a value in the EXIF part is, by the number of its type. */
    private const BYTES = [1 => 1, 1, 2, 4, 8, 1, 1, 2, 4, 8, 4, 8];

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
        [$width, $height] = @getimagesizefromstring($content) ?: [0, 0];
        $photo = $width * $height > self::PIXELS ? null : @imagecreatefromstring($content);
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

    private static function orientation(string $path): int
    {
        [, $exif, $short, $long] = self::exif((string) file_get_contents($path, length: 256 * 1024));
        foreach (self::entries($exif, 4, $short, $long) as $entry => $tag) {
            if ($tag === 0x0112) {
                return unpack($short, $exif, $entry + 8)[1];
            }
        }

        return 1;
    }

    /** The same file, but it does not say any more where it was taken. Zeros stand there instead: the picture stays as it is, and so does the length, by which a file that is sent twice is known. */
    public static function withoutPlace(string $content): string
    {
        [$start, $exif, $short, $long] = self::exif($content);
        $clean = $exif;
        $wipe = function (int $from, int $length) use (&$clean): void {
            $length = max(0, min($length, strlen($clean) - $from));
            $clean = substr_replace($clean, str_repeat("\0", $length), $from, $length);
        };
        foreach (self::entries($exif, 4, $short, $long) as $pointer => $tag) {
            if ($tag !== 0x8825) {
                continue;
            }
            $wipe(unpack($long, $exif, $pointer + 8)[1], 2);
            foreach (self::entries($exif, $pointer + 8, $short, $long) as $entry => $tag) {
                $value = unpack("{$short}type/{$long}count/{$long}place", $exif, $entry + 2);
                $length = $value['count'] * (self::BYTES[$value['type']] ?? 8);
                // What does not fit into four bytes stands elsewhere, and the entry says where.
                if ($length > 4) {
                    $wipe($value['place'], $length);
                }
                $wipe($entry, 12);
            }
        }

        $content = substr_replace($content, $clean, $start, strlen($clean));
        // Drones and programs for photos write it once more, in words. Spaces stand there instead.
        foreach (self::parts($content) as $at => $size) {
            if (substr($content, $at, 20) === 'http://ns.adobe.com/') {
                $said = preg_replace_callback('/\bgps\w*(?:=["\']|>)\K[^"\'<]+/i', fn (array $place) => str_repeat(' ', strlen($place[0])), substr($content, $at, $size));
                $content = substr_replace($content, $said, $at, strlen($said));
            }
        }

        return $content;
    }

    /**
     * What a phone writes into a JPEG besides the picture. The exif extension is not everywhere, so it is read by hand.
     *
     * @return array{int, string, string, string} where it begins, what stands there, and how its numbers of two and of four bytes are written
     */
    private static function exif(string $data): array
    {
        foreach (self::parts($data) as $at => $size) {
            if (substr($data, $at, 6) === "Exif\0\0") {
                $exif = substr($data, $at + 6, max(0, $size - 6));

                return [$at + 6, $exif, ...str_starts_with($exif, 'II') ? ['v', 'V'] : ['n', 'N']];
            }
        }

        return [0, '', 'n', 'N'];
    }

    /** @return iterable<int, int> the length of every part in which something is told about the picture, by the place where it begins */
    private static function parts(string $data): iterable
    {
        for ($at = 2; $at + 4 <= strlen($data) && $data[$at] === "\xFF" && $data[$at + 1] !== "\xDA"; $at += 2 + $size) {
            $size = unpack('n', $data, $at + 2)[1];
            if ($data[$at + 1] === "\xE1") {
                yield $at + 4 => max(0, $size - 2);
            }
        }
    }

    /**
     * One list of what stands there.
     *
     * @param  int  $pointer  the place that says where this list begins
     * @return iterable<int, int> the number of every entry, by the place where the entry begins
     */
    private static function entries(string $exif, int $pointer, string $short, string $long): iterable
    {
        $start = $pointer + 4 <= strlen($exif) ? unpack($long, $exif, $pointer)[1] : strlen($exif);
        $left = $start + 2 <= strlen($exif) ? unpack($short, $exif, $start)[1] : 0;
        for ($entry = $start + 2; $left > 0 && $entry + 12 <= strlen($exif); $left--, $entry += 12) {
            yield $entry => unpack($short, $exif, $entry)[1];
        }
    }
}
