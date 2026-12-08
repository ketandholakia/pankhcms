<section class="block-contact">
    @php($blockHtml = $block->content ?? ($data['text'] ?? ''))
    <h3>{{ $block->title ?? ($data['title'] ?? '') }}</h3>
    {!! sanitize_html(is_string($blockHtml) ? $blockHtml : '') !!}
</section>
