<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\ImageStore;

/** POST /v1/admin/uploads (multipart: file, folder): product photos and banners. */
final class UploadController extends AdminController
{
    public function __construct(private readonly ImageStore $images)
    {
    }

    public function store(Request $request): Response
    {
        $folder = Validator::make($request->all(), [
            'folder' => 'required|in:' . implode(',', array_keys(ImageStore::FOLDERS)),
        ])->validate()['folder'];

        $file = $request->files()['file'] ?? null;

        return Response::data($this->images->storeUpload(is_array($file) ? $file : [], $folder), [], 201);
    }
}
