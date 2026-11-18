<?php

namespace App\Http\Controllers\API;

use App\Models\CmsPage;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Legal / help pages (terms, privacy, refund policy, ...) served to the
 * client apps, which fall back to bundled copy when a slug is unpublished.
 */
class CmsPageController extends BaseController
{
    public function show(string $slug): JsonResponse
    {
        $page = CmsPage::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->first(['slug', 'title', 'content', 'type', 'updated_at']);

        if (! $page) {
            return $this->error('Page not found', null, 404);
        }

        return $this->success($page);
    }

    public function index(): JsonResponse
    {
        return $this->success(CmsPage::query()->orderBy('slug')->get());
    }

    public function upsert(Request $request, AuditService $audit, string $slug): JsonResponse
    {
        $validator = Validator::make(['slug' => $slug] + $request->all(), [
            'slug' => 'required|string|max:100|regex:/^[a-z0-9-]+$/',
            'title' => 'required|string|max:200',
            'content' => 'required|string|max:200000',
            'type' => 'sometimes|in:static,faq,help,policy',
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $page = CmsPage::firstOrNew(['slug' => $slug]);
        $old = $page->exists ? $page->only(['title', 'content', 'type', 'is_active']) : [];
        $page->fill($data)->save();

        $old === []
            ? $audit->created($page, $page->toArray())
            : $audit->updated($page, $old, $page->only(['title', 'content', 'type', 'is_active']));

        return $this->success($page, 'Page saved');
    }
}
