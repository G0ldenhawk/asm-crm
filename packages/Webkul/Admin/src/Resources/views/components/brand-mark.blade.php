@props([
    'class' => 'h-9 w-auto',
])

<svg {{ $attributes->merge(['class' => $class]) }} viewBox="0 0 139 48" role="img" aria-label="ASM.crm" xmlns="http://www.w3.org/2000/svg">
    <title>ASM.crm</title>
    <style>
        .asm-crm-wordmark__accent { fill: #0E90D9; }
        .dark .asm-crm-wordmark__accent { fill: #7DD3FC; }
    </style>
    <text x="2" y="37" fill="currentColor" font-family="Inter, Arial, sans-serif" font-size="35" font-weight="750" letter-spacing="-1.5">ASM</text>
    <text class="asm-crm-wordmark__accent" fill="#0E90D9" x="83" y="37" font-family="Inter, Arial, sans-serif" font-size="25" font-weight="550" letter-spacing="0.1">.crm</text>
</svg>
