# "External services" text for your plugin's readme

WordPress.org asks each plugin to [name the outside services it uses](https://developer.wordpress.org/plugins/wordpress-org/common-issues/#undocumented-3rd-party), what it sends to them and when. A plugin with the TrustedLogin Client uses TrustedLogin and your own website. With agent access, it also uses an AI service.

Copy the text below to your `readme.txt`. Then:

1. Replace each part in `[brackets]`.
2. Remove the paragraphs marked *Agent access* if you didn't turn it on.
3. Remove the paragraph marked *Webhook* if you registered no webhook on your TrustedLogin dashboard.
4. If you use the `trustedlogin/{namespace}/envelope/meta` filter, say what you add to it. TrustedLogin stores it without encryption, so don't put personal data in it.

This text describes version 1.13.0 of the Client. Look at this page again when you update the Client.

```
== External services ==

This plugin includes TrustedLogin, which lets you give [Vendor] support temporary access to your site. No one gets access until an administrator of your site allows it on the Grant Support Access page.

= TrustedLogin =

[TrustedLogin](https://www.trustedlogin.com) keeps the details that [Vendor] needs to log in. Your site sends it nothing before you grant access.

When you grant or extend access, your site sends:

* the address of your site
* the ID of the WordPress user who grants access
* the time access ends
* an access key, which is made from [your license key / the address of your site] and can't be turned back into it
* an ID and encrypted details for the login. Only [Vendor] can read them.
* the version of TrustedLogin, and the public keys of [Vendor]'s account and of this access

Agent access: If you also allow [Vendor]'s AI agent, the encrypted details say which actions it may run, who may use it and until when. They also hold the agent code that the Grant Support Access page shows you.

When [Vendor] support logs in, your site asks TrustedLogin whether the access is still valid. It sends the time, the address of your site, and the IP address and browser name of the person who logs in. If a login fails, or if someone tries several wrong logins, your site reports it with the same details and says what went wrong.

Agent access: Your site also asks this at the start of each session of [Vendor]'s AI agent. It then sends the IP address and software name of the server the agent calls from, that an AI agent is asking, and a code made from the ID of the session. The code can't be turned back into the ID. TrustedLogin counts each session as a support login.

When you revoke access, or when access ends, your site asks TrustedLogin to delete the details of that access.

WordPress adds its version and the address of your site to each of these requests.

[Terms of service](https://www.trustedlogin.com/authorized-user-terms/), [privacy policy](https://www.trustedlogin.com/privacy-policy/).

= [Vendor] =

Your site downloads the public encryption key of [Vendor] from [vendor website]. It does this when an administrator opens the Grant Support Access page and when access is granted, at most once in ten minutes. WordPress adds its version and the address of your site to the request.

Agent access: Your site also downloads the public keys that show whether a request really comes from [Vendor]'s AI agent. It does this when an administrator opens the Grant Support Access page or a request from [Vendor], when the AI agent is allowed, and about every ten minutes while the agent works. This request holds the version of TrustedLogin and nothing about your site.

Agent access: If you allow [Vendor]'s AI agent, it can run the actions you ticked on the Grant Support Access page. Your site sends the results to [Vendor]. You can read every request on that page, and pause or end the agent's access there. It ends with support access, and after 72 hours at most.

Webhook: When you grant, extend or revoke access, and when [Vendor] support logs in, your site tells [Vendor] at [webhook website]. It sends the address of your site, what happened and, if there is one, the reference of your support request. When you grant or extend access, it also sends the access key. [If you fill in a message, or tick the box to share the health information of your site, it sends that too.]

[Terms of service]([vendor terms URL]), [privacy policy]([vendor privacy URL]).

= [AI service] =

Agent access: The AI service [AI service] reads the results of the actions that [Vendor]'s AI agent runs on your site. [Vendor] sends them, not your site. Nothing is sent before you allow the agent. [Say how long the service keeps them, and whether it trains its models with them.] [If staff may use the agent: Support staff of [Vendor] may also read the results with an AI tool of their own.]

[Terms of service]([AI service terms URL]), [privacy policy]([AI service privacy URL]).
```

## Where this comes from

`tests/test-agent-requests.php` records each request of a site that opens the page, grants access, answers an agent and revokes access. It fails when the Client sends another request or another field.

One request is not in the text, because customers don't get to it by themselves: when an administrator adds `?debug` to the address of the Grant Support Access page, the page asks `app.trustedlogin.com` whether the service is online.
