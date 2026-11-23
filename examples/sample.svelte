<!-- Cart.svelte: line items with a total, a coupon field and an async price check. -->
<script lang="ts">
  import { fade } from 'svelte/transition';
  import Row from './Row.svelte';

  export let items: { id: number; name: string; price: number; qty: number }[] = [];
  let coupon = '';
  let open = true;

  $: total = items.reduce((sum, i) => sum + i.price * i.qty, 0);
  const check = (code: string) => fetch(`/api/coupons/${code}`).then((r) => r.json());
</script>

<svelte:head>
  <title>Cart ({items.length})</title>
</svelte:head>

{#if items.length === 0}
  <p class="empty">Your cart is empty.</p>
{:else if total > 1000}
  <p class="notice {open ? 'open' : ''}" transition:fade>Free shipping!</p>
{:else}
  <p>Add {1000 - total} more for free shipping.</p>
{/if}

<ul>
  {#each items as item, index (item.id)}
    <Row {...item} position={index + 1} on:remove={() => (items = items.filter((i) => i.id !== item.id))} />
  {/each}
</ul>

<input bind:value={coupon} class:invalid={coupon.length > 12} on:keydown|preventDefault={submit}>

{#await check(coupon)}
  <span>Checking&hellip;</span>
{:then result}
  {@html result.message}
{:catch error}
  <span class="error">{error.message}</span>
{/await}

<style>
  .empty { color: #888; }
  .invalid { outline: 2px solid crimson; }
</style>
