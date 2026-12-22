@props(['items', 'flip' => false, 'panelClass' => ''])

{{--
    Links inside a header dropdown. A link with links of its own opens a panel
    beside the dropdown, on hover or keyboard focus. `flip` opens it to the
    left, for dropdowns near the right edge of the screen.
--}}
@php($linkClass = 'px-4 py-2 text-sm font-normal text-on-surface-variant transition-colors hover:bg-surface-low hover:text-brand')

<div class="{{ $panelClass }}">
    @foreach ($items as $item)
        @if ($item->children->isNotEmpty())
            <div class="group/sub relative">
                <button type="button" class="{{ $linkClass }} flex w-full items-center justify-between gap-2 text-start group-hover/sub:bg-surface-low group-hover/sub:text-brand" aria-haspopup="true">
                    {{ $item->label }} <x-site.icon name="chevron_right" class="text-[16px]!" />
                </button>
                <div @class([
                    'invisible absolute -top-2 z-50 w-56 opacity-0 transition group-focus-within/sub:visible group-focus-within/sub:opacity-100 group-hover/sub:visible group-hover/sub:opacity-100',
                    'start-full ps-1' => ! $flip,
                    'end-full pe-1' => $flip,
                ])>
                    <div class="{{ $panelClass }}">
                        @foreach ($item->children as $child)
                            <a href="{{ $child->href() }}" @if ($child->open_in_new_tab) target="_blank" rel="noopener" @endif class="{{ $linkClass }} block">{{ $child->label }}</a>
                        @endforeach
                    </div>
                </div>
            </div>
        @else
            <a href="{{ $item->href() }}" @if ($item->open_in_new_tab) target="_blank" rel="noopener" @endif class="{{ $linkClass }} block">{{ $item->label }}</a>
        @endif
    @endforeach
</div>
