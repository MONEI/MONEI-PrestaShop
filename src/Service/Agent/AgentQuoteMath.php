<?php

namespace PsMonei\Service\Agent;

/**
 * Turn a priced PrestaShop cart into the agent.quote answer of shop contract v1.2.
 *
 * Every amount, in and out, is an integer in minor units (major × 100). MONEI
 * checks the answer by quote rules 1-6: subtotal is the sum of the line nets, tax is
 * the line taxes plus the shipping tax, and total is subtotal + shipping + tax. The
 * total must also be what the create charges, so the cart total wins: any rounding
 * remainder goes into the net of the last priced line.
 *
 * Pure, so the unit suite can load it.
 */
final class AgentQuoteMath
{
    /**
     * A line's net and tax are the shop's rounded figures before cart rules. An
     * option's amount and tax are the carrier's net shipping and its tax;
     * freeShipping marks a carrier a valid automatic rule makes free. A selected id
     * that is not an option counts as none. The totals hold the automatic rules'
     * product discount (net, and its tax) and the cart total with tax, with the
     * selected shipping or with none.
     *
     * @param array<int, array{id: string, title: string, quantity: int, net: int, tax: int}> $lines
     * @param array<int, array{id: string, title: string, amount: int, tax: int, freeShipping?: bool}> $shippingOptions
     * @param array{discount: int, discountTax: int, total: int} $totals
     * @param array<int, array{code: string, lineId?: string}> $messages
     *
     * @return array|null the answer in the v1.2 key order, or null when an amount would be negative
     */
    public static function build(array $lines, array $shippingOptions, ?string $selected, array $totals, string $currency, array $messages): ?array
    {
        $options = [];
        $shipping = 0;
        $shippingTax = 0;
        foreach ($shippingOptions as $option) {
            $isFree = !empty($option['freeShipping']);
            $amount = $isFree ? 0 : $option['amount'];
            $amountTax = $isFree ? 0 : $option['tax'];
            if ($amount < 0 || $amountTax < 0) {
                return null;
            }
            $options[] = ['id' => $option['id'], 'title' => $option['title'], 'amount' => $amount];
            if ($selected !== null && $option['id'] === $selected) {
                $shipping = $amount;
                $shippingTax = $amountTax;
            }
        }

        $nets = self::fold(array_column($lines, 'net'), $totals['discount']);
        $taxes = self::fold(array_column($lines, 'tax'), $totals['discountTax']);
        // Before the remainder step, which could lift a negative net back up.
        if ($nets && min($nets) < 0) {
            return null;
        }

        $tax = array_sum($taxes) + $shippingTax;
        $last = self::lastPositive(array_column($lines, 'net'));
        if ($last !== null) {
            $nets[$last] += $totals['total'] - $shipping - $tax - array_sum($nets);
        }

        $quoteLines = [];
        foreach ($lines as $i => $line) {
            if ($nets[$i] < 0 || $taxes[$i] < 0) {
                return null;
            }
            $quoteLines[] = [
                'id' => $line['id'],
                'title' => $line['title'],
                'quantity' => $line['quantity'],
                'unitAmount' => (int) round($nets[$i] / $line['quantity']),
                'amountTax' => $taxes[$i],
                'amountTotal' => $nets[$i] + $taxes[$i],
            ];
        }

        $subtotal = array_sum($nets);

        return [
            'lines' => $quoteLines,
            'shippingOptions' => $options,
            'totals' => [
                'subtotal' => $subtotal,
                'tax' => $tax,
                'shipping' => $shipping,
                'total' => $subtotal + $shipping + $tax,
            ],
            'currency' => $currency,
            'messages' => $messages,
        ];
    }

    /**
     * The index of the last positive amount, else the last index; null when empty.
     *
     * @param int[] $amounts
     */
    private static function lastPositive(array $amounts): ?int
    {
        $last = null;
        foreach ($amounts as $i => $amount) {
            if ($amount > 0) {
                $last = $i;
            }
        }

        return $last ?? array_key_last($amounts);
    }

    /**
     * Take a discount off the amounts pro rata, with the remainder on the last
     * positive amount, or on the amounts before it when the last cannot hold it.
     * The quote carries no discount line: core re-adds automatic cart rules in
     * validateOrder, so their discount is folded into the line amounts. Nets carry
     * the net discount and taxes its tax, so a line without tax keeps a tax of 0.
     *
     * @param int[] $amounts
     *
     * @return int[]
     */
    private static function fold(array $amounts, int $discount): array
    {
        $last = self::lastPositive($amounts);
        if ($last === null) {
            return $amounts;
        }

        $sum = array_sum($amounts);
        $given = 0;
        foreach ($amounts as $i => $amount) {
            if ($i === $last) {
                continue;
            }
            $share = $sum > 0 ? (int) round($discount * $amount / $sum) : 0;
            $amounts[$i] = $amount - $share;
            $given += $share;
        }
        $amounts[$last] -= $discount - $given;
        // Rounded shares can leave the last amount more remainder than it holds.
        foreach ($amounts as $i => $amount) {
            if ($amounts[$last] >= 0) {
                break;
            }
            if ($i !== $last && $amount > 0) {
                $moved = min($amount, -$amounts[$last]);
                $amounts[$i] -= $moved;
                $amounts[$last] += $moved;
            }
        }

        return $amounts;
    }
}
