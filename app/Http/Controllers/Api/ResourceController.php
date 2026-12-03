<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResourceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $model = $this->resolveModel($request);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        return response()->json($model->newQuery()->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        $model = $this->resolveModel($request);
        $record = $model->newQuery()->create($request->except(['page', 'per_page']));

        return response()->json(['data' => $record], Response::HTTP_CREATED);
    }

    public function show(Request $request, string $record): JsonResponse
    {
        return response()->json([
            'data' => $this->resolveRecord($request, $record),
        ]);
    }

    public function update(Request $request, string $record): JsonResponse
    {
        $model = $this->resolveRecord($request, $record);
        $model->update($request->except(['page', 'per_page']));

        return response()->json(['data' => $model->fresh()]);
    }

    public function destroy(Request $request, string $record): JsonResponse
    {
        $model = $this->resolveRecord($request, $record);
        $model->delete();

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    protected function resolveRecord(Request $request, string $record): Model
    {
        return $this->resolveModel($request)->newQuery()->findOrFail($record);
    }

    protected function resolveModel(Request $request): Model
    {
        $modelClass = $request->route('model');

        abort_unless(
            is_string($modelClass)
                && class_exists($modelClass)
                && is_subclass_of($modelClass, Model::class),
            Response::HTTP_NOT_FOUND,
            'Resource model is not configured.'
        );

        return new $modelClass();
    }
}
