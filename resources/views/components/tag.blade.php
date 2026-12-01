@props(['label', 'tone'])

<span {{ $attributes->merge(['class' => 'tag tag-'.$tone]) }}>{{ $label }}</span>
