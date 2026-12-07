@props(['label' => 'Más'])
<details {{ $attributes->class(['pc-menu','admin-action-menu']) }} @toggle="positionMenu($event)"><summary>{{ $label }}</summary><div class="pc-popover admin-menu-options">{{ $slot }}</div></details>
