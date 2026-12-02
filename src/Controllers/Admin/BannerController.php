<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Banner;
use App\Services\ImageStore;

/** The home page's banners for staff: an image (uploaded to the "banners" folder), a title, text and a link. */
final class BannerController extends AdminController
{
    public function __construct(private readonly Banner $banners, private readonly ImageStore $images)
    {
    }

    /** GET /v1/admin/banners */
    public function index(Request $request): Response
    {
        return Response::data($this->banners->all(false));
    }

    /** POST /v1/admin/banners */
    public function store(Request $request): Response
    {
        $data = $this->validated($request->all());
        $data['sort_order'] ??= $this->banners->nextPosition();

        return Response::data($this->banners->find($this->banners->create($data)), [], 201);
    }

    /** PUT /v1/admin/banners/{id} */
    public function update(Request $request): Response
    {
        $id = $this->id($request);
        $this->banners->find($id) ?? throw HttpException::notFound('This banner does not exist.');
        $data = $this->validated($request->all());
        if ($data['sort_order'] === null) {
            unset($data['sort_order']);
        }
        $this->banners->update($id, $data);

        return Response::data($this->banners->find($id));
    }

    /** DELETE /v1/admin/banners/{id} */
    public function destroy(Request $request): Response
    {
        $id = $this->id($request);
        $banner = $this->banners->find($id) ?? throw HttpException::notFound('This banner does not exist.');
        $this->banners->delete($id);
        $this->images->delete($banner['image']['path']);

        return Response::noContent();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validated(array $input): array
    {
        $data = Validator::make($input, [
            'image' => 'required|string|max:255',
            'title' => 'required|string|min:2|max:120',
            'text' => 'nullable|string|max:250',
            'button_label' => 'nullable|string|max:40',
            'link' => 'nullable|string|max:255',
            'position' => 'nullable|int|min:-100000|max:100000',
            'is_active' => 'nullable|bool',
        ])->validate();

        $size = str_starts_with($data['image'], 'uploads/banners/') ? $this->images->dimensions($data['image']) : null;
        if ($size === null) {
            throw new ValidationException(['image' => 'Upload the banner image again.']);
        }
        $link = trim((string) ($data['link'] ?? '')) ?: null;
        if ($link !== null && preg_match('#^(/[^\s]*|https://[^\s]+)$#', $link) !== 1) {
            throw new ValidationException(['link' => 'Use a page of the shop, e.g. /men/jeans-pants, or an address starting with https://']);
        }
        $label = trim((string) ($data['button_label'] ?? '')) ?: null;
        if ($label !== null && $link === null) {
            throw new ValidationException(['link' => 'A button needs a link.']);
        }

        return [
            'image_path' => $data['image'],
            'image_width' => $size['width'],
            'image_height' => $size['height'],
            'title' => trim($data['title']),
            'text' => trim((string) ($data['text'] ?? '')) ?: null,
            'button_label' => $label,
            'link' => $link,
            'sort_order' => $data['position'] ?? null,
            'is_active' => ($data['is_active'] ?? true) ? 1 : 0,
        ];
    }
}
