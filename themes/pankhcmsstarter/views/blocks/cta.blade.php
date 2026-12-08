<section class="block-cta">
    @php($blockHtml = $block->content ?? ($data['text'] ?? ''))
    <h3>{{ $block->title ?? ($data['title'] ?? '') }}</h3>
    <p>{!! sanitize_html(is_string($blockHtml) ? $blockHtml : '') !!}</p>
</section>
