# Connect Claude to a site

Lets Claude read and change a site: its pages, posts and other content, its
settings, SureCart, and the settings other plugins keep. An administrator
approves it on the site, and can disconnect it at any time.

Claude **can**: read content (including drafts), create content (as drafts
unless told to publish), edit content, move content to the bin, add
categories and tags, and, through the site's own routes (see "Everything else
on the site" below), change the site's settings, SureCart's products, prices
and other store records, and the settings other plugins keep. Where Forge is
installed, it can also work with Forge projects and tasks (see below).

Claude **cannot**: add files to the media library or delete them, install, switch on or delete plugins or
themes, or create or change users or application passwords. Only an
administrator can use any of it.

Every change, whichever way it is made, is listed in **BlueWorx → Claude
changelog** with who, which session, what it was before and after, and whether
it worked.

---

## 1. Switch it on

1. In wp-admin, go to **BlueWorx → Enhancements → Security & Access**.
2. Turn on **Connect Claude**, and save.
3. Click **Open Connect Claude page** (or go to **BlueWorx → Connect Claude**).
4. Click **Copy address**. It looks like `https://yoursite.com/blueworx-mcp`.

## 2. Add it in Claude

1. In Claude, go to the connectors settings and add a **custom connector**.
2. Give it a name (for example the site name) and paste the address.
3. Leave the advanced client ID and secret fields empty.
4. Click **Connect**.

## 3. Approve it on the site

1. Claude opens the site. Sign in as an **administrator** if asked.
2. Check the screen says the right site, then click **Allow**.
3. You go back to Claude, and the connector shows as connected.

Done. Ask Claude things like "list the draft pages on my site" or "write a
draft blog post about our opening hours".

---

## Disconnecting

- **One connection:** BlueWorx → Connect Claude → **Disconnect** beside it.
- **Everyone:** **Disconnect all**, or switch the function off.

A connection also stops working by itself if the person who approved it stops
being an administrator, or if Claude is not used for 30 days.

## Forge projects and tasks

On a site running Forge, Claude can also list projects and tasks, read one in
full, create a task, change its title, description, due date, assignee,
reviewer or priority, set the planned hours and dates for each role, say
where it came from, confirm its client, move its status, and add a comment.

Claude can also read the team's capacity: each person's hours, week by
week, after leave and the work already booked. Ask about one person to see
the tasks taking up their time. Claude cannot change anyone's working week
or leave; that stays in Forge.

- Status changes follow Forge's workflow. If Forge is waiting on something
  first (a reviewer, say), Claude is told what is missing.
- Sending work back to an earlier status needs a reason, as it does in Forge.
- New tasks start at Future Idea. Claude needs a project or a client site to
  put them on.
- To move a new task on, Forge needs a reviewer, where the work came from,
  and the client confirmed. Claude can give all three, and should only
  confirm the client when it knows the client is right.
- Other sign-offs Forge asks for later (approvals, review results) are still
  done in Forge by the people it names.

### Everything else in Forge

Those tools cover the everyday work. For the rest of Forge, Claude has two
more: one lists every route Forge has (clients and their sites, people, working
weeks and leave, reminders, recurring work, packages, onboarding, meetings,
reports, saved views, integrations, settings), and the other calls any of them.
Installing Forge's own updates is the one thing kept out of reach. Only
administrators can connect Claude, so this is an administrator's
reach, and Forge still applies its own checks and gates to every call. Every
change made this way is listed under **Recent changes by Claude**.

On a site without Forge, none of this is offered.

## SureCart shop

On a site running SureCart, Claude can read products, prices, orders, subscriptions, customers, coupons, store settings, the store's look and sales totals over time. Most records link to the SureCart screen where they can be changed, so Claude can tell you where to go. Lists can't be filtered by date, but sales totals can. Those four tools only read. To change the shop, Claude uses the site's own routes (next section): it can change products, prices, coupons, store settings and the other store records through SureCart's own routes, and SureCart applies its own checks to each change. Claude's page and category tools still leave SureCart's own product, collection and form records and its checkout, shop and account pages alone, so those are changed through SureCart's routes or in SureCart itself. Accounts without access to customer details still can't see them.

## Everything else on the site

Two tools open the rest of the site to the administrator who approved the
connection:

- **list_site_routes** shows what the site can be asked to do: WordPress's
  own routes, SureCart's (`surecart/v1`) and each other plugin's.
- **site_request** calls one of them: read it, add, change or delete. It runs
  as the administrator, so WordPress's and each plugin's own permission checks
  and validation apply, exactly as in the admin. Claude is told to read a record
  before changing it.

The tools check on every call that the person is an administrator, and anyone
else is refused. The approval screen says site-wide changes are part of what
you allow. A connection made before that screen said so stays content only (the
Connect Claude screen marks it) until you disconnect it and connect again. Anything that looks like a key, token or password is left out
of what Claude sees. These routes are never callable, because they would hand
over the site rather than change it: installing, switching on or deleting
plugins and themes, creating or changing users, application passwords, the
batch route and the block directory. Forge has its own tools.

A change made this way shows in the Claude changelog as "Site POST
/wp/v2/settings" and the like, with the record before and after where it can
be read.

## Good to know

- Everything Claude changes is listed under **Recent changes by Claude** and in
  the **Claude changelog**.
- WordPress keeps revisions, so an edit can be undone from the page editor.
- **Elementor pages:** their layout is stored separately, so Claude's edits to
  their content do not show on the live page. Claude is told this.

## If it does not connect

- **"Only administrators can connect Claude"** — sign in with an administrator
  account.
- **Claude says it cannot authenticate** — the host may be stripping the
  sign-in header. On Apache, add this to `.htaccess` above the WordPress block:
  `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`
- **A security plugin or firewall blocks it** — allow the addresses
  `/blueworx-mcp`, `/blueworx-oauth/` and `/.well-known/oauth-`.
