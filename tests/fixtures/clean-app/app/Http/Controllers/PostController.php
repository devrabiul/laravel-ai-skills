<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePostRequest;
use App\Models\Post;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PostController extends Controller
{
    public function index(Request $request)
    {
        $sort = in_array($request->input('sort'), ['created_at', 'title'], true) ? $request->input('sort') : 'created_at';

        $posts = Post::with('author:id,name')
            ->withCount('comments')
            ->orderBy($sort)
            ->paginate(min($request->integer('per_page', 20), 100));

        return view('posts.index', ['posts' => $posts, 'total' => Post::count()]);
    }

    public function show(Post $post)
    {
        Gate::authorize('view', $post);

        return view('posts.show', ['post' => $post]);
    }

    public function update(UpdatePostRequest $request, Post $post)
    {
        Gate::authorize('update', $post);
        $post->update($request->validated());

        return redirect()->route('posts.show', $post);
    }

    public function edit(int $id, Request $request)
    {
        $post = $request->user()->posts()->findOrFail($id);

        return view('posts.edit', ['post' => $post]);
    }

    public function archive()
    {
        Post::where('archived', false)->chunkById(500, function ($posts) {
            Post::whereIn('id', $posts->modelKeys())->update(['archived' => true]);
        });
    }
}
