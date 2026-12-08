# LAN E-Commerce | CSC 415
## Phase 1 — frontend prototype and API contract
Responsive offline-first storefront, cart, simulated wallet checkout, account screens, order history and administrator preview. All assets are local. Demo state is in browser memory only; refreshing resets it. No backend, real authentication, actual payment or concurrency guarantee exists in this phase.
 
Open public/index.html directly, or place the repository in XAMPP htdocs and visit http://localhost/bank/public/. For LAN preview, use the host's private IPv4 instead of localhost on devices joined to the same network. Allow Apache through the private-network firewall. Do not expose the development server to the internet.

The next phase uses PHP sessions, PDO and MySQL/MariaDB InnoDB, with server-side cart, authorization and atomic checkout. See [API contract](docs/api-contract.md). The mock controls demonstrate navigation only; admin access and balances are not trusted or shared across devices. No credentials should be real.
