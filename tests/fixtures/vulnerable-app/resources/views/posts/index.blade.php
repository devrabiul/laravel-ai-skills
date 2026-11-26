<h1>Posts ({{ \App\Models\User::count() }} authors)</h1>
@foreach ($posts as $post)
    <article>
        <h2>{{ $post->title }}</h2>
        <p>By {{ $post->author->name }} in {{ $post->category->name }}</p>
        <div>{!! $post->body !!}</div>
        <a href="{{ $post->author->website }}">site</a>
    </article>
@endforeach
