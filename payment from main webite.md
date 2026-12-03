# Payments from MohaveDeals

## Summary

Provide two public payment flows on the main website, **MohaveDeals**. Buyers do not need a LandPay account or activated client portal. The customer-facing experience stays on MohaveDeals; LandPay may handle payment records and processing internally.

This document describes proposed work only. No payment-flow implementation is included.

## 1. Property reservation payment

- The existing **Reserve Now** button supplies the property reference and reservation amount.
- Display the property and fixed amount at checkout; verify both server-side rather than trusting browser-supplied values.
- Collect buyer name, email, phone, and optional notes.
- Encourage Zelle, Cash App, and Venmo with prominent payment instructions.
- Offer credit card payment with the applicable processing fee and full total shown before confirmation.
- Support new buyers who do not yet have a client record or contract in LandPay.

## 2. General public payment

- Provide a separate public payment form on MohaveDeals.
- Let the payer enter any positive payment amount and notes describing its purpose.
- Collect payer contact details and offer the same payment methods.
- Support existing clients without portal access, one-off purchases, liquidated goods, and other payment purposes.
- Do not automatically assign payments to a client or plan based solely on free-text notes.

## Records and notifications

- Email admin for payment submissions, clearly distinguishing reported offline payments awaiting verification from confirmed successful card payments.
- Sending an offline payment notification does not itself confirm receipt of money.
- LandPay may retain payment records before a client or plan exists, then allow admin to associate them with a client, contract, property reservation, or other purchase without recording the money twice.
- A LandPay admin notification is optional and remains undecided.
- Customer-facing pages remain on MohaveDeals even if LandPay handles the backend.

## Details to settle before implementation

- Reservation terms, confirmation timing, expiration, and handling competing buyers.
- Whether offline methods use payment instructions only or verified provider integrations.
- Card processor, applicable fee calculation, and reuse of existing LandPay payment infrastructure.
- Admin email recipients, buyer confirmations, and whether to add LandPay notices.
- Secure communication between MohaveDeals and LandPay, duplicate-payment protection, and assignment of payments received before contract setup.
