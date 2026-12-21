<?php

namespace App\Modules\AI\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Published support guidance is managed by admins and included as reference text (2026-12-07). */
final class AiKnowledgeBaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->admin($request);
        $articles = DB::table('ai_kb_articles')->orderBy('title')->get()->map(fn ($row) => $this->decodeArticle($row));
        return response()->json(['data' => $articles]);
    }

    public function store(Request $request, AuditService $audit): JsonResponse
    {
        $actor = $this->admin($request);
        $data = $this->validateArticle($request);
        $data['tags'] = json_encode($data['tags'] ?? [], JSON_THROW_ON_ERROR);
        $id = DB::table('ai_kb_articles')->insertGetId($data + ['updated_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
        $audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'AiKbArticle', 'entityId' => $id, 'newValues' => ['title' => $data['title'], 'audience' => $data['audience'], 'is_published' => $data['is_published']]]);
        return response()->json(['data' => $this->decodeArticle(DB::table('ai_kb_articles')->find($id))], 201);
    }

    public function update(Request $request, int $article, AuditService $audit): JsonResponse
    {
        $actor = $this->admin($request);
        $row = DB::table('ai_kb_articles')->where('id', $article)->first(); abort_unless($row, 404);
        $data = $this->validateArticle($request);
        $data['tags'] = json_encode($data['tags'] ?? [], JSON_THROW_ON_ERROR);
        DB::table('ai_kb_articles')->where('id', $article)->update($data + ['updated_by' => $actor->id, 'updated_at' => now()]);
        $audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'AiKbArticle', 'entityId' => $article, 'oldValues' => ['title' => $row->title, 'audience' => $row->audience, 'is_published' => $row->is_published], 'newValues' => ['title' => $data['title'], 'audience' => $data['audience'], 'is_published' => $data['is_published']]]);
        return response()->json(['data' => $this->decodeArticle(DB::table('ai_kb_articles')->find($article))]);
    }

    public function destroy(Request $request, int $article, AuditService $audit): JsonResponse
    {
        $actor = $this->admin($request);
        $row = DB::table('ai_kb_articles')->where('id', $article)->first(); abort_unless($row, 404);
        DB::table('ai_kb_articles')->where('id', $article)->delete();
        $audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'AiKbArticle', 'entityId' => $article, 'oldValues' => ['title' => $row->title]]);
        return response()->json(['message' => 'Help article deleted.']);
    }

    private function validateArticle(Request $request): array
    {
        return $request->validate(['title' => ['required', 'string', 'max:255'], 'body' => ['required', 'string', 'max:50000'], 'tags' => ['nullable', 'array'], 'tags.*' => ['string', 'max:40'], 'audience' => ['required', 'in:STUDENT,APPLICANT,ALL'], 'is_published' => ['required', 'boolean']]);
    }

    private function admin(Request $request): User
    {
        $user = $request->user(); abort_unless($user instanceof User, 401);
        abort_unless($user->hasAnyRole('admin'), 403, 'Only admins can edit help articles.');
        return $user;
    }

    private function decodeArticle(?object $row): ?array
    {
        if (!$row) return null;
        $data = (array) $row;
        $data['tags'] = $data['tags'] ? json_decode($data['tags'], true) : [];
        $data['is_published'] = (bool) $data['is_published'];
        return $data;
    }
}
