<h1>Posts ({{ $total }})</h1>
@foreach ($posts as $post)
    <article>
        <h2>{{ $post->title }}</h2>
        <p>By {{ $post->author->name }} · {{ $post->comments_count }} comments · {{ $post->created_at->diffForHumans() }}</p>
    </article>
@endforeach
{{ $posts->links() }}
