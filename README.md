# Asyntai - AI Chatbot for Sylius

Create and launch AI assistant/chatbot for your Sylius website in minutes. It talks to your visitors, helps, explains, never misses a chat and can increase conversion rates! All while knowing your website, customized just for you. Your Sylius website can now talk.

This plugin embeds the Asyntai chatbot on your Sylius site and provides a simple admin interface to connect your site to Asyntai.

**New in 1.1.0: the chatbot knows your catalogue.** After you connect, the chatbot reads your products (name, description, price, offer price, stock, variants, categories) and your shipping, payment and contact details, so it answers shoppers with current facts. It reads only what a visitor of the chosen channel can see, never customers, orders or cost prices. You can switch sharing off at any time.


## Why choose Asyntai?

* **Increase conversions**: Instant, human like replies keep shoppers engaged and buying.

* **Never miss a chat**: The AI replies day and night, even when your team is offline.

* **Knows your website**: Customized just for you; it follows your instructions.

* **Works in all languages**: Automatically detects and answers in the visitor's language.

* **Fast responses (1-3s)**: Keeps customers from bouncing.

## Installation

### Via Composer (recommended)

```bash
composer require asyntai/sylius-chatbot-plugin
```

Then run:

```bash
php bin/console asyntai:install
php bin/console assets:install public
php bin/console cache:clear
```

### Manual Installation

1. Copy the plugin folder to your Sylius project
2. Register the plugin in `config/bundles.php`:
   ```php
   return [
       // ... other bundles
       Asyntai\SyliusChatbotPlugin\AsyntaiSyliusChatbotPlugin::class => ['all' => true],
   ];
   ```

3. Import the routes in `config/routes/asyntai_chatbot.yaml`:
   ```yaml
   asyntai_chatbot:
       resource: '@AsyntaiSyliusChatbotPlugin/Resources/config/routes.yaml'
   ```

4. Create the settings table, either with your migrations (`php bin/console doctrine:migrations:migrate`, the plugin registers its own migration) or with the install command:
   ```bash
   php bin/console asyntai:install
   ```

5. Install assets:
   ```bash
   php bin/console assets:install public
   ```

6. Clear cache:
   ```bash
   php bin/console cache:clear
   ```

**Note:** Alternatively, if you don't want to use a plugin, you can also get a JavaScript snippet at [asyntai.com/dashboard](https://asyntai.com/dashboard) and manually insert it into your web pages.

## Configuration

After installation:

1. Go to Admin Panel -> Asyntai AI Chatbot -> Settings
2. Click "Get started" to connect your Asyntai account
3. Sign in or create a free account
4. The plugin will automatically save your connection
5. The chatbot is now live on your site!
6. Set up your chatbot, review chat logs and more at: [asyntai.com/dashboard](https://asyntai.com/dashboard)

Don't have an account yet? Create a free Asyntai account at [asyntai.com/auth](https://asyntai.com/auth)

## What the chatbot may read

Under **Asyntai Chatbot** in the admin menu, the switch **Share products and shop information with the chatbot** controls sharing. With more than one channel, you also choose which channel's catalogue, prices and language are shared.

| Shared | Never shared |
| --- | --- |
| Enabled products in the chosen channel: name, description, price, offer price, stock, variants, categories, main image | Disabled products, products not in the channel |
| Shipping methods and their fees, payment methods | Customers, orders, carts |
| The channel's contact email, phone and address | Cost prices, admin users |

Asyntai reads this once a day through `/asyntai/feed`. The feed answers only requests signed with a secret that your shop and Asyntai agree on when you connect, and refuses every other request. Switching sharing off makes the feed empty, and Asyntai then removes what it read before. **Disconnect** deletes the secret.

### Updating from 1.0.0

```bash
composer update asyntai/sylius-chatbot-plugin
php bin/console assets:install public
php bin/console cache:clear
```

Your connection stays. Open **Asyntai Chatbot** in the admin and click **Connect again** once, so the chatbot can start reading your products.

## Managing Your Chatbot

Once connected, you can manage your chatbot settings, review chat logs, and customize AI responses at:
[asyntai.com/dashboard](https://asyntai.com/dashboard)



## Requirements

- Sylius 2.0 or higher (version 1.1.0 is tested on Sylius 2.2.13 and 2.3.3)
- PHP 8.2 or higher
- Symfony 7.0 or higher
- Backend admin access for configuration
- If your Sylius version is not compatible, you can still use Asyntai by getting a JavaScript snippet from [asyntai.com/dashboard](https://asyntai.com/dashboard)



## Have a question?
Email us at hello@asyntai.com or try our chatbot directly at [asyntai.com/](https://asyntai.com/)


![Asyntai AI chatbot 1](https://asyntai.com/static/images/ai-chatbot-for-websites-1.png)
![Asyntai AI chatbot 2](https://asyntai.com/static/images/ai-chatbot-for-websites-2.png)
![Asyntai AI chatbot 3](https://asyntai.com/static/images/ai-chatbot-for-websites-3.png)
![Asyntai AI chatbot 4](https://asyntai.com/static/images/ai-chatbot-for-websites-4.png)
![Asyntai AI chatbot 5](https://asyntai.com/static/images/ai-chatbot-for-websites-5.png)
