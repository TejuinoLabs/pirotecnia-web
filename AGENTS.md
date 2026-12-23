# Pirotecnia San Rafael

## Project information

- Organization: TejuinoLabs
- Project: Pirotecnia San Rafael
- Environment: Production
- Engineering standards: TejuinoLabs Engineering Standards

## Technology stack

- PHP
- Laravel
- Livewire
- Alpine.js
- Tailwind CSS
- Vite
- MySQL / MariaDB

Determine exact versions from the project configuration and dependency manifests.

## Engineering standards

Apply the global TejuinoLabs Engineering Standards.

Consult the Laravel standards located at:

`~/.codex/engineering-standards/stacks/laravel/`

## Project documentation

Consult the following documents when relevant and available:

- `docs/PROJECT_CONTEXT.md`
- `docs/ARCHITECTURE.md`
- `docs/BUSINESS_RULES.md`
- `docs/DATA_MODEL.md`
- `docs/API_CONTRACTS.md`
- `docs/adr/`
- `docs/features/`

Do not assume that missing documentation represents an implemented requirement.

## Business domains

- Point of sale.
- Inventory.
- Product catalog.
- Customers.
- Pricing.
- Promotions.
- Consignment.
- Events.
- Employee payments.
- Customer portal.
- Reports.

## Project constraints

- Preserve production compatibility.
- Protect inventory and financial data integrity.
- Preserve existing sales and payment records.
- Maintain existing customer pricing rules.
- Avoid breaking mobile application API contracts.
- Do not modify business rules without authorization.
- Avoid unnecessary architectural migrations.
- Prioritize usability and performance in the point of sale.

## Testing

Discover available testing and validation commands from the repository.

Add regression tests for changes affecting sales, payments, pricing, inventory, authorization, and other critical business operations.

## Documentation

Document significant changes to business rules, database schemas, API contracts, and architectural decisions.

Use Mermaid diagrams when appropriate.

## Deployment

Do not deploy to production or modify production infrastructure without explicit authorization.
