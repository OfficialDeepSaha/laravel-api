<?php

namespace App\Http\Controllers;

use App\Models\Article;
use Illuminate\Http\Request;

class ArticleController extends Controller
{
    public function index(Request $request) {
        $query = Article::query()->orderBy('created_at', 'desc');

        if ($request->filled('updated')) {
            $updated = filter_var($request->query('updated'), FILTER_VALIDATE_BOOLEAN);
            $query->where('updated', $updated);
        }

        if ($request->filled('original_id')) {
            $query->where('original_id', (int) $request->query('original_id'));
        }

        return $query->paginate(20);
    }

    public function show($id) {
        return Article::findOrFail($id);
    }

    public function store(Request $request) {
        $data = $request->validate([
            'source_url' => 'nullable|string|url',
            'title' => 'required|string|max:255',
            'summary' => 'nullable|string',
            'content_html' => 'required|string',
            'content_text' => 'required|string',
            'updated' => 'boolean',
            'references' => 'nullable|array',
            'references.*' => 'string|url',
            'original_id' => 'nullable|exists:articles,id',
        ]);

        return Article::create($data);
    }

    public function update(Request $request, $id) {
        $article = Article::findOrFail($id);
        $data = $request->validate([
            'source_url' => 'nullable|string|url',
            'title' => 'sometimes|required|string|max:255',
            'summary' => 'nullable|string',
            'content_html' => 'sometimes|required|string',
            'content_text' => 'sometimes|required|string',
            'updated' => 'boolean',
            'references' => 'nullable|array',
            'references.*' => 'string|url',
            'original_id' => 'nullable|exists:articles,id',
        ]);
        $article->update($data);
        return $article;
    }

    public function destroy($id) {
        Article::findOrFail($id)->delete();
        return response()->noContent();
    }
}
