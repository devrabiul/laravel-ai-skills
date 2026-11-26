<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\Post;
use Illuminate\Http\Request;

class PostController extends Controller
{
    public function index(Request $request)
    {
        $posts = Post::latest()->paginate($request->input('per_page'));

        foreach ($posts as $post) {
            $post->latest_comment = Comment::where('post_id', $post->id)->latest()->first();
            $post->comment_total = $post->comments()->count();
        }

        $total = Post::where('published', true)->get()->count();
        $all = Post::all();

        return view('posts.index', compact('posts', 'total', 'all'));
    }

    public function archive()
    {
        Post::where('archived', false)->chunk(500, function ($posts) {
            foreach ($posts as $post) {
                $post->update(['archived' => true]);
            }
        });
    }

    public function stats()
    {
        return Post::whereYear('created_at', 2026)->inRandomOrder()->where('title', 'like', '%news%')->get();
    }
}
