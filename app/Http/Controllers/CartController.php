<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductOption;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CartController extends Controller
{
    public function viewCart(): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $cart = Cart::firstOrCreate(
            ['created_by' => $user->id],
            ['updated_by' => $user->id, 'expires_at' => now()->addDays(7)]
        );

        $relations = ['items.product.images', 'items.branch'];
        
        if (method_exists(new \App\Models\CartItem(), 'productOption')) {
            $relations[] = 'items.productOption';
        }

        $cart->load($relations);

        return response()->json([
            'success' => true,
            'message' => 'Shopping cart contents retrieved successfully.',
            'data' => $cart
        ], 200);
    }

    public function addItem(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $validator = Validator::make($request->all(), [
            'branch_id'         => 'required|exists:branches,id',
            'product_id'        => 'required|exists:products,id',
            'product_option_id' => 'nullable|exists:product_options,id',
            'quantity'          => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors'  => $validator->errors(),
            ], 422);
        }

        try {
            $cart = DB::transaction(function () use ($request, $user) {
                // 1. Cart for this user
                $cart = Cart::firstOrCreate(
                    ['created_by' => $user->id],
                    [
                        'updated_by' => $user->id,
                        'expires_at' => now()->addDays(7),
                    ]
                );

                // 2. Product + branch stock/price
                $product = Product::findOrFail($request->product_id);

                $branchPivot = $product->branches()
                    ->where('branch_id', $request->branch_id)
                    ->first();

                if (!$branchPivot) {
                    $branchPivot = $product->branches()
                        ->where('branches.id', $request->branch_id)
                        ->first();
                }

                if (!$branchPivot) {
                    throw new \RuntimeException(
                        'This product is not available at the selected branch location.',
                        422
                    );
                }

                // 3. Mixed-branch guard
                $firstItem = $cart->items()->first();
                if ($firstItem && (int) $firstItem->branch_id !== (int) $request->branch_id) {
                    throw new \RuntimeException(
                        'Your cart contains items from another branch location. Clear cart first.',
                        400
                    );
                }

                // 4. Existing line (same product + same option, or both null)
                $query = CartItem::where('cart_id', $cart->id)
                    ->where('branch_id', $request->branch_id)
                    ->where('product_id', $request->product_id);

                if ($request->filled('product_option_id')) {
                    $query->where('product_option_id', $request->product_option_id);
                } else {
                    $query->whereNull('product_option_id');
                }

                $cartItem = $query->first();
                $currentQty = $cartItem ? (int) $cartItem->quantity : 0;
                $totalQty = $currentQty + (int) $request->quantity;

                $stock = (int) ($branchPivot->pivot->stock ?? 0);
                if ($stock < $totalQty) {
                    throw new \RuntimeException(
                        "Insufficient stock. Only {$stock} items available at this branch.",
                        422
                    );
                }

                // 5. Price
                $basePrice = $branchPivot->pivot->price ?? $product->price;
                $unitPrice = (float) $basePrice;

                if ($request->filled('product_option_id')) {
                    $option = ProductOption::where('id', $request->product_option_id)
                        ->where('product_id', $product->id)
                        ->first();

                    if (!$option) {
                        throw new \RuntimeException(
                            "The selected option does not exist for product [{$product->name}].",
                            422
                        );
                    }

                    $unitPrice += (float) $option->price;
                }

                // 6. Insert or update
                if ($cartItem) {
                    $cartItem->update([
                        'quantity'   => $totalQty,
                        'price'      => $unitPrice,
                        'updated_by' => $user->id,
                    ]);
                } else {
                    $data = [
                        'cart_id'    => $cart->id,
                        'branch_id'  => $request->branch_id,
                        'product_id' => $request->product_id,
                        'quantity'   => (int) $request->quantity,
                        'price'      => $unitPrice,
                        'created_by' => $user->id,
                        'updated_by' => $user->id,
                    ];

                    if ($request->filled('product_option_id')) {
                        $data['product_option_id'] = $request->product_option_id;
                    }

                    CartItem::create($data);
                }

                return $cart;
            });

            // Load relations after commit
            $relations = ['items.product.images', 'items.branch'];
            if (method_exists(new CartItem(), 'productOption')) {
                $relations[] = 'items.productOption';
            }
            $cart->load($relations);

            return response()->json([
                'success' => true,
                'message' => 'Item added to cart successfully.',
                'data'    => $cart,
            ], 200);

        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            if (!in_array($code, [400, 422], true)) {
                $code = 422;
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $code);

        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Failed to add item to cart: ' . $e->getMessage(),
            ], 500);
        }
    }
    /**
     * Remove an explicit single item row from the shopping cart.
     */
    public function removeItem($itemId): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $cartItem = CartItem::where('id', $itemId)
            ->whereHas('cart', function ($query) use ($user) {
                $query->where('created_by', $user->id);
            })->first();

        if (!$cartItem) {
            return response()->json(['success' => false, 'message' => 'Item not found in your cart.'], 404);
        }

        $cartItem->delete(); // Only drops this row!

        $cart = Cart::where('created_by', $user->id)->first();
        if ($cart) { $cart->load(['items.product', 'items.branch']); }

        return response()->json(['success' => true, 'message' => 'Specific product removed.', 'data' => $cart]);
    }

    /**
     * Completely empty all contents inside the authenticated user's cart.
     */
    public function clearCart(): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $cart = Cart::where('created_by', $user->id)->first();

        if ($cart) {
            $cart->items()->delete(); 
        }

        return response()->json([
            'success' => true,
            'message' => 'Your shopping cart has been cleared completely.',
            'data' => $cart ? $cart->load('items') : null
        ], 200);
    }

    /**
     * Update the quantity of a specific item in the authenticated user's cart.
     */
    public function updateItemQuantity(Request $request, $itemId): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        // Validate that quantity is provided and is a safe number
        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false, 
                'message' => 'Validation error.', 
                'errors' => $validator->errors()
            ], 422);
        }

        // Find the user's cart item row securely
        $cartItem = CartItem::where('id', $itemId)
            ->whereHas('cart', function ($query) use ($user) {
                $query->where('created_by', $user->id);
            })->first();

        if (!$cartItem) {
            return response()->json(['success' => false, 'message' => 'Item not found in your cart.'], 404);
        }

        // Update with the requested quantity
        $cartItem->update([
            'quantity' => $request->input('quantity')
        ]);

        // Reload root cart with all necessary relationships so images show perfectly on frontend refresh
        $cart = Cart::where('created_by', $user->id)->first();
        if ($cart) {
            $cart->load([
                'items.product.images',
                'items.product.options',
                'items.branch'
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Cart quantity updated successfully.',
            'data' => $cart
        ], 200);
    }
}
