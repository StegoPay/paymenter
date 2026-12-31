{{-- Shown in Paymenter's payment window when the "Powered by" setting is on; off, customers go straight to the checkout. --}}
<div class="flex flex-col gap-4">
    <p class="text-base/80">Pay {{ $invoice->formattedRemaining }} in cryptocurrency on the next page.</p>
    <div>
        <a href="{{ $url }}" class="flex items-center gap-2 justify-center bg-primary text-white text-sm font-semibold hover:bg-primary/80 py-2.5 lg:py-2 px-4.5 rounded-md w-full duration-300 cursor-pointer">
            Continue to payment
        </a>
        <div class="text-center text-base/70">{!! $poweredBy !!}</div>
    </div>
</div>
