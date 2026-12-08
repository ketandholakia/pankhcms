<section class="block-hero">
    @php($blockHtml = $block->content ?? ($data['text'] ?? ''))
    <h2>{{ $block->title ?? ($data['title'] ?? '') }}</h2>
    {!! sanitize_html(is_string($blockHtml) ? $blockHtml : '') !!}
</section>
