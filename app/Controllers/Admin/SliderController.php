<?php

namespace App\Controllers\Admin;

use App\Core\Uploads;
use App\Models\SliderImage;
use Illuminate\Database\Capsule\Manager as Capsule;

class SliderController
{
    public function index()
    {
        $sliders = SliderImage::orderBy('sort_order')->get();
        echo \Flight::get('blade')->render('admin.slider.index', compact('sliders'));
    }

    public function create()
    {
        echo \Flight::get('blade')->render('admin.slider.create');
    }

    public function store()
    {
        self::ensureSliderSchema();

        if (!self::linkIsSafe($_POST['link'] ?? '')) {
            \Flight::redirect('/admin/slider?status=invalid-link');
            return;
        }

        $data = $_POST;
        $image = self::storeImage();
        if ($image === false) {
            return;
        }
        if ($image !== null) {
            $data['image_path'] = $image;
        }
        $payload = [
            'image_path' => $data['image_path'] ?? '',
            'link' => $data['link'] ?? '',
            'sort_order' => (int)($data['sort_order'] ?? 0),
        ];

        $payload = array_merge($payload, self::buildTextPayload($data));

        if (self::hasColumn('active')) {
            $payload['active'] = !empty($data['active']) ? 1 : 0;
        }

        SliderImage::create($payload);
        \App\Middleware\PageCache::clear();
        \Flight::redirect('/admin/slider');
    }

    /**
     * Store the optional slider image through App\Core\Uploads ("slider"
     * profile: content-sniffed JPEG/PNG/GIF/WebP that must decode).
     * Returns the public URL, null when no image was sent, or false
     * after redirecting with an error status.
     *
     * @return string|null|false
     */
    private static function storeImage()
    {
        $file = $_FILES['image'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $stored = Uploads::store($file, 'slider');
        if (!$stored['ok']) {
            $status = in_array($stored['code'], [Uploads::ERR_INVALID_TYPE, Uploads::ERR_INVALID_IMAGE], true)
                ? 'invalid-type'
                : 'upload-failed';
            \Flight::redirect('/admin/slider?status=' . $status);
            return false;
        }

        return $stored['url'];
    }

    public function edit($id)
    {
        $slider = SliderImage::find($id);
        if (!$slider) {
            \Flight::redirect('/admin/slider?status=not-found');
            return;
        }
        echo \Flight::get('blade')->render('admin.slider.edit', compact('slider'));
    }

    public function update($id)
    {
        self::ensureSliderSchema();

        $slider = SliderImage::find($id);
        if (!$slider) {
            \Flight::redirect('/admin/slider?status=not-found');
            return;
        }
        if (!self::linkIsSafe($_POST['link'] ?? '')) {
            \Flight::redirect('/admin/slider?status=invalid-link');
            return;
        }
        $data = $_POST;
        $image = self::storeImage();
        if ($image === false) {
            return;
        }
        if ($image !== null) {
            $slider->image_path = $image;
        }
        $textPayload = self::buildTextPayload($data);
        foreach ($textPayload as $key => $value) {
            $slider->{$key} = $value;
        }
        $slider->link = $data['link'] ?? '';
        $slider->sort_order = (int)($data['sort_order'] ?? 0);
        if (self::hasColumn('active')) {
            $slider->active = !empty($data['active']) ? 1 : 0;
        }
        $slider->save();
        \App\Middleware\PageCache::clear();
        \Flight::redirect('/admin/slider');
    }

    public function delete($id)
    {
        $slider = SliderImage::find($id);
        if ($slider) {
            $slider->delete();
            \App\Middleware\PageCache::clear();
        }
        \Flight::redirect('/admin/slider');
    }

    /**
     * The slider link is echoed into an href attribute: only safe URL
     * schemes (http, https, mailto, tel, relative) are accepted. An
     * empty link (no button) is fine.
     */
    private static function linkIsSafe($link): bool
    {
        $link = trim((string) $link);
        return $link === '' || \App\Core\HtmlSanitizer::isSafeUrl($link);
    }

    private static function buildTextPayload(array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $caption = trim((string) ($data['caption'] ?? ''));

        $payload = [];

        if (self::hasColumn('title')) {
            $payload['title'] = $title !== '' ? $title : $caption;
        }

        if (self::hasColumn('description')) {
            $payload['description'] = $description;
        }

        if (self::hasColumn('caption')) {
            $payload['caption'] = $caption !== '' ? $caption : $title;
        }

        return $payload;
    }

    private static function ensureSliderSchema(): void
    {
        try {
            $schema = Capsule::schema();
            if (!$schema->hasTable('slider_images')) {
                return;
            }

            if (!$schema->hasColumn('slider_images', 'title')) {
                $schema->table('slider_images', function ($table) {
                    $table->string('title')->nullable();
                });
            }

            if (!$schema->hasColumn('slider_images', 'description')) {
                $schema->table('slider_images', function ($table) {
                    $table->text('description')->nullable();
                });
            }

            if (!$schema->hasColumn('slider_images', 'caption')) {
                $schema->table('slider_images', function ($table) {
                    $table->string('caption')->nullable();
                });
            }

            if (!$schema->hasColumn('slider_images', 'active')) {
                $schema->table('slider_images', function ($table) {
                    $table->boolean('active')->default(1);
                });
            }
        } catch (\Throwable $e) {
            // Keep slider management usable even if schema repair fails.
        }
    }

    private static function hasColumn(string $column): bool
    {
        try {
            return Capsule::schema()->hasTable('slider_images')
                && Capsule::schema()->hasColumn('slider_images', $column);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
