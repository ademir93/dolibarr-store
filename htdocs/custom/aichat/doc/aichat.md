# AiChat module

A chat page in Dolibarr. The answers come from a Hermes Agent container, which uses the model
(Claude or ChatGPT) and calls the tools of this module.

```
browser -> ajax/chat.php -> Hermes /v1/runs -> model
                               |
                               +-> mcp.php -> AiChatTools (reads)
                                           -> AiChatActions::propose (stores a proposal)
browser -> Confirm -> AiChatActions::confirm (changes Dolibarr)
```

## Rules

- **The AI cannot change anything.** Its `propose_` tools store a row in `llx_aichat_action`. Only
  the Confirm button of the same user runs it, once, within its time limit, with that user's own rights.
- **Every tool runs as the user who chats.** Each message gets a random token that Hermes passes back
  in `chat_token`. It is stored hashed and stops working when the answer is finished.
  `AICHAT_MCP_KEY` alone gives no access to data.
- **Only administrators** can open the chat, the log and the setup page (`aichatIsAdmin()`). The rights
  "use" and "log" are needed on top of that, and give nothing to a user who is not an administrator.
- A price or name that changed after the proposal makes Confirm fail. The user asks again.
- New users are created without password, permissions or administrator role.
- *AI log* shows every proposed change and every tool call.

## What the AI knows

1. Fixed rules (`AiChatConversation::buildInstructions()`).
2. The instructions on the setup page: about the shop, the client's requests, what to focus on.
3. Notes saved from chats with "remember that ...". They can be deleted on the setup page.
4. nopCommerce: `nopcommerce_guide` reads the documents in `nopcommerce/doc`, the other
   `nopcommerce_` tools read the state of the sync. Shopify is not included.
5. The webshop itself: the `nopcommerce_shop_` tools read orders, sales and stock live, through
   `NopCommerceShop` in the nopCommerce module, which holds the address and the key. The AI never sees
   the key, and the webshop sends no customer names or contacts.

Data that the tools return is sent to the model provider. That includes customer names and
contact details when the question needs them.

## Models

The user chooses the model under the messages, and can change it during a chat. The list comes from
Hermes and holds the models of every provider that has a key in `/opt/dolibarr/.env`. "Default" is
`AICHAT_MODEL`. The choice is saved with the chat, in `llx_aichat_conversation.model`.

## Language

The welcome text and the suggestions are in Serbian (Latin), for every user. The constant `AICHAT_LANG`
changes that, for example to `en_US`. Buttons, proposals and results follow the language of the user in
Dolibarr. The AI answers in the language of the question.

## Articles with sizes and colours

`propose_create_product` takes the article, its variants, other prices or stock for some of them, and the
warehouse, so one Confirm does it all. `propose_add_variants` adds sizes or colours to an article, and
`propose_adjust_stocks` corrects the stock of many sizes in one warehouse. An attribute has to exist. A
value that does not exist is created, and the card says so. Not possible when Dolibarr uses several price
levels.

`propose_create_attribute` makes a new attribute with values, and `propose_add_attribute_values` adds
values to one, without a product. The card warns when a name differs by one letter from one that exists.
A new value comes last, its order can be changed on the attribute page of Dolibarr.

## Moving stock

`propose_transfer_stock` moves up to 200 products or sizes between two warehouses with one Confirm. An
article without a quantity stands for all the stock of its variants in the source warehouse. The quantities
are fixed when the card is made, and Confirm is refused when there is no longer enough. It all moves, or
nothing does. From the nopCommerce source warehouse to the webshop warehouse, every size is also queued as
a transfer for the webshop, like on the native transfer page.

## Add a tool

- Group and add up in the tool, not in the AI. It once shortened a list of hundreds of sizes and gave a
  size the wrong price. That is why `search_products` returns one row for each article, with
  `variants_by_price`.

- Read: add it to `AiChatTools::definitions()` and write the method, `my_tool` becomes `myTool()`.
  Check the rights with `need()`.
- Change: add `propose_my_change` to `AiChatActions::definitions()`, with a case in `prepare()`
  (check, and describe for the user) and in `execute()`.

## Install

See "AI chat" in [deploy/README.md](../../../../deploy/README.md). Environment variables win over
the values on the setup page.

## Tests

```bash
./vendor/bin/phpunit --no-configuration htdocs/custom/aichat/test/AiChatToolsTest.php
```

They run against the configured database and roll back, like the tests of the nopCommerce module.
