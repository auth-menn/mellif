<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ChangeOrderStatusRequest;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\QrisPaymentSettlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->string('status')->toString();
        $orders = Order::query()
            ->select(['id', 'user_id', 'order_number', 'total', 'status', 'created_at'])
            ->with('user:id,name')
            ->when(
                in_array($status, ['pending_payment', 'paid', 'processing', 'rejected', 'cancelled'], true),
                fn ($query) => $query->where('status', $status),
            )->latest()->paginate(20)->withQueryString();

        return Inertia::render('admin/orders/index', ['orders' => $orders, 'status' => $status]);
    }

    public function show(Order $order): Response
    {
        return Inertia::render('admin/orders/show', ['order' => $order->load(['user:id,name,email', 'items'])]);
    }

    public function update(ChangeOrderStatusRequest $request, Order $order, QrisPaymentSettlement $settlement): RedirectResponse
    {
        $newStatus = $request->validated('status');
        if ($newStatus === 'processing'
            && $order->payment_method_code === 'qris'
            && $order->status === 'pending_payment'
            && $order->qris_payment_status !== 'paid') {
            $settlement->confirmManually($order, $request->validated('notes'));
            Log::info('QRIS payment manually confirmed by admin.', [
                'admin_id' => $request->user()->id,
                'order_id' => $order->id,
            ]);

            return Inertia::flash('toast', ['type' => 'success', 'message' => 'admin.orderPaymentConfirmed'])->back();
        }

        DB::transaction(function () use ($request, $order, $newStatus): void {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $terminalStatuses = ['rejected', 'cancelled'];

            if (in_array($lockedOrder->status, $terminalStatuses, true)) {
                abort(422, 'Status pesanan yang sudah ditutup tidak dapat diubah.');
            }

            if ($newStatus === 'processing'
                && $lockedOrder->payment_method_code === 'qris'
                && $lockedOrder->qris_payment_status === 'paid'
                && ! $lockedOrder->stock_deducted) {
                abort(422, 'Pesanan dibayar ini harus menyelesaikan peninjauan stok terlebih dahulu.');
            }

            if (in_array($newStatus, $terminalStatuses, true) && $lockedOrder->stock_deducted) {
                $lockedOrder->load('items');
                $quantitiesByVariant = $lockedOrder->items
                    ->whereNotNull('variant_id')
                    ->groupBy('variant_id')
                    ->map(fn ($items): int => $items->sum('qty'));
                $variants = ProductVariant::query()
                    ->whereIn('id', $quantitiesByVariant->keys())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($quantitiesByVariant as $variantId => $quantity) {
                    $variants->get((int) $variantId)?->increment('stock', $quantity);
                }

                $lockedOrder->stock_deducted = false;
            }

            $lockedOrder->update([
                'status' => $newStatus,
                'notes' => $request->validated('notes') ?? $lockedOrder->notes,
            ]);
        });

        return Inertia::flash('toast', ['type' => 'success', 'message' => 'admin.orderUpdated'])->back();
    }
}
