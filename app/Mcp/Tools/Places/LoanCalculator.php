<?php

namespace App\Mcp\Tools\Places;

use App\Mcp\Apps\LoanApp;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\McpListingSearch\HomeLoan;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * A home loan's monthly payment, fees and cash up front from a price or one of our listings, or the price a monthly
 * budget or income reaches, for everyone, with no switch: it is arithmetic, ASA-GPT's own (HomeLoan), so Claude and ASA
 * give the same figures. Drawn as a box in the chat (LoanApp).
 */
#[Name('loan_calculator')]
#[Title('Monthly payment calculator')]
#[Description('Use this, not a web search or your own arithmetic, for a home loan in the Philippines: the monthly payment (monthly amortization, mortgage, housing loan) of a house and lot, condo or lot price, or of one of our listings by its id, with the down payment, the loan, the total interest, the income a bank wants, the closing costs (fees and taxes) and the cash needed up front, and the monthly payment over 10 to 30 years at Pag-IBIG and bank rates; or the other way, how much house a monthly budget or a monthly income can afford. Not given, it uses 20% down and the bank rate and term set on the site (the answer says which). An estimate by the standard formula, not a bank\'s or Pag-IBIG\'s quote. Read-only.')]
#[RendersApp(LoanApp::class)]
final class LoanCalculator extends FhTool
{
    protected function open(User $user, McpRole $role): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'price' => $schema->integer()->min(HomeLoan::MIN_PRICE)->max(HomeLoan::MAX_PRICE)->description('The price in pesos, for its monthly payment: "4.5M" is 4500000.'),
            'listing_id' => $schema->integer()->min(1)->description('Instead of a price: one of our live listings for sale or foreclosed, by its id (find_listings gives it), for its price.'),
            'monthly_budget' => $schema->integer()->min(1000)->max(10_000_000)->description('Instead: what the person can pay a month, in pesos, for the price it reaches.'),
            'monthly_income' => $schema->integer()->min(1000)->max(100_000_000)->description('Instead: the person\'s monthly income in pesos; banks allow about 35% of it for the payment.'),
            'down_payment_pct' => $schema->number()->min(1)->max(HomeLoan::MAX_DOWN_PCT)->description('The down payment, a percent of the price (default 20).'),
            'years' => $schema->integer()->min(1)->max(HomeLoan::MAX_YEARS)->description('The loan term in years (default 20; Pag-IBIG and banks go up to 30).'),
            'rate_pct' => $schema->number()->min(0.5)->max(HomeLoan::MAX_RATE_PCT)->description('The interest rate, a percent a year (default 6.5).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'price' => ['nullable', 'integer', 'min:'.HomeLoan::MIN_PRICE, 'max:'.HomeLoan::MAX_PRICE],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'monthly_budget' => ['nullable', 'integer', 'min:1000', 'max:10000000'],
            'monthly_income' => ['nullable', 'integer', 'min:1000', 'max:100000000'],
            'down_payment_pct' => ['nullable', 'numeric', 'min:1', 'max:'.HomeLoan::MAX_DOWN_PCT],
            'years' => ['nullable', 'integer', 'min:1', 'max:'.HomeLoan::MAX_YEARS],
            'rate_pct' => ['nullable', 'numeric', 'min:0.5', 'max:'.HomeLoan::MAX_RATE_PCT],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        // Some clients send every optional argument, as an empty string when they have nothing to put in it.
        return app(HomeLoan::class)->work(array_filter($input, fn (mixed $value): bool => $value !== '' && $value !== null));
    }
}
