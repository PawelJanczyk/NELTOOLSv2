<label class="dxl-row" onclick="event.stopPropagation()">
    <input type="checkbox" name="paths[]" value="{{ $c->path }}" {{ $c->selected ? 'checked' : '' }}>
    <span>{{ $c->name }}</span>
</label>
<span class="dxl-row"><span class="cnt num-mono">{{ number_format($c->product_count, 0, ',', ' ') }} / {{ number_format($c->in_stock_count, 0, ',', ' ') }}@if($c->min_b2b_price !== null) · {{ number_format($c->min_b2b_price, 0, ',', ' ') }}–{{ number_format($c->max_b2b_price, 0, ',', ' ') }} zł @endif</span></span>
