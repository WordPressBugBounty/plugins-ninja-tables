(function(){"use strict";const m=window.jQuery;class y{static init(t,e){this.$table=t,this.settings=e,this.bindEvents(t,e),this.bindCartSync(),this.bindRedrawMarks(t)}static bindRedrawMarks(t){!t||typeof t.on!="function"||t.off(".ntFctMarks").on("postdraw.ft.table.ntFctMarks draw.dt.ntFctMarks",()=>{this._inCart&&this.clearRemovedMarks(this._inCart,t)})}static bindCartSync(){this._cartSyncBound||(this._cartSyncBound=!0,window.addEventListener("fluentCartNotifyCartDrawerItemChanged",()=>this.scheduleCartSync()))}static scheduleCartSync(){clearTimeout(this._cartSyncTimer),this._cartSyncTimer=setTimeout(()=>this.syncCartBars(),300)}static syncCartBars(){const t=[...new Set(m(".ninjatable_cart_wrapper.fluent-cart[data-table_id]").toArray().map(c=>c.getAttribute("data-table_id")))],{ajax_url:e,ninja_table_public_nonce:n}=window.ninja_footables||{},a=this._hasMarks||m(".nt_fct_add_cart_wrapper.added").length>0;if(!t.length&&!a||!e)return;const r=this._cartSyncRequest=(this._cartSyncRequest||0)+1;return m.post(e,{action:"ninja_table_wp_fct_cart_fragments",nonce:n,table_ids:t}).done(c=>{r!==this._cartSyncRequest||!(c!=null&&c.success)||!c.fragments||(this.applyCartFragments(c.fragments),Array.isArray(c.in_cart)&&(this._inCart=c.in_cart.map(String),this.clearRemovedMarks(this._inCart)))})}static clearRemovedMarks(t,e=null){const n=t.map(String),a=".nt_fct_add_cart_wrapper.added";(e?e.find(a):m(a)).toArray().forEach(r=>{const c=r.querySelector('[class*="nt_fct_add_to_cart_"]');(!c||!n.includes(String(c.getAttribute("data-variation_id"))))&&m(r).removeClass("added")})}static placeCartBar(t,e,n){const a=m(`.ninjatable_cart_wrapper.fluent-cart[data-table_id="${parseInt(t,10)}"]`);if(a.length){a.replaceWith(e);return}const r=m(".ninjatable_cart_wrapper.fluent-cart:not([data-table_id])");if(r.length){r.replaceWith(e);return}m(".ninjatable_cart_wrapper.fluent-cart").length||this.tableWrapper(t,n).append(e)}static tableWrapper(t,e){const n=e&&e.closest?e.closest(".ninja_table_wrapper"):null;if(n&&n.length)return n;const a=parseInt(t,10);return m(`.ninja_table_wrapper[id="footable_parent_${a}"], .ninja_table_wrapper[id="ninja_dt_parent_${a}"]`)}static applyCartFragments(t){Object.keys(t).forEach(e=>{const n=parseInt(e,10);n&&t[e]&&m(`.ninjatable_cart_wrapper.fluent-cart[data-table_id="${n}"]`).replaceWith(t[e])})}static bindEvents(t,e){this.bindVariationChange(t),this.bindQuantity(t),this.bindAddToCart(t,e)}static bindEventsFor(t,e){this.bindEvents(t,e)}static getNewUrl(t,e,n){if(!t)return t;let a;try{a=new URL(t,window.location.href)}catch{return t}return a.searchParams.set("item_id",e),a.searchParams.set("quantity",n),a.toString()}static updateCartButtons(t,{variationId:e,quantity:n}={}){t.each(function(){const a=m(this);e!==void 0&&a.attr("data-variation_id",e),n!==void 0&&a.attr("data-quantity",n);const r=a.attr("href");r&&a.attr("href",y.getNewUrl(r,a.attr("data-variation_id"),a.attr("data-quantity")||1))})}static bindVariationChange(t){t.on("change",".nt_fct_variations_select",function(e){const n=m(this),a=n.find(":selected"),r=n.closest("tr"),c=n.closest(".nt_fct_variations_wrapper").data("product_id"),g=a.data("variation_id")||0,f=a.data("formatted_price")||"",v=a.data("compared_price")||"",C=a.data("image_src")||"",j=a.data("stock")||0,k=r.data("is_compare_row")||!1,w=r.data("row_id")||!1,i=p=>{if(r.hasClass("child"))return r.find(p).add(r.prev("tr").find(p));const h=r.find(p);return h.length?h:r.parent().find(p)};let o=i(".nt_fct_product_price_wrapper");k&&(o=i('[data-pid="'+c+'"] .nt_fct_product_price_wrapper')),o.find(".nt_fct_product_price").text(f);const s=o.find(".nt-fct-compared-price");v?s.text(v).show():s.hide();let d=i(".fct_product_image");w?d=i(`[data-row_id="${r.data("row_id")}"] .fct_product_image`):k&&(d=i(`[data-pid="${c}"] .fct_product_image`)),C&&d&&d.attr("src",C);let l=i(".nt_fct_product_stock");k&&(l=i('[data-pid="'+c+'"] .nt_fct_product_stock')),l.length&&l.attr("data-product_stock",j).text(j),y.updateCartButtons(i(`.nt_fct_add_to_cart_${c}, .nt_fct_buy_now_${c}`),{variationId:g})})}static bindQuantity(t){t.on("change",".nt_fct_quantity",function(){const e=m(this),n=e.data("product_id"),a=Math.max(1,parseInt(e.val(),10)||1);e.val(a),y.updateCartButtons(t.find(`.nt_fct_add_to_cart_${n}, .nt_fct_buy_now_${n}`),{quantity:a})})}static bindAddToCart(t,e){t.on("click",'[class*="nt_fct_add_to_cart_"]:not(.loading)',function(n){var f;n.preventDefault();const a=m(this),r=a.parent();if(a.data("processing"))return;a.data("processing",!0),r.addClass("loading"),a.prop("disabled",!0);const c=(f=n.target)==null?void 0:f.dataset;if(!c)return;const g={product_id:c.product_id,variation_id:parseInt(c.variation_id),quantity:c.quantity};y._ajaxAdd([g],a,r,e)})}static refreshFluentCart(){var n,a;const t=window.fluentCartCart;if(!t)return;const e=typeof t.refreshDrawer=="function"?t.refreshDrawer():(n=t.getCart)==null?void 0:n.call(t);(a=e==null?void 0:e.catch)==null||a.call(e,()=>{})}static _ajaxAdd(t,e,n,a){const{ajax_url:r,ninja_table_public_nonce:c}=window.ninja_footables||{},g=(a==null?void 0:a.table_id)||this.settings.table_id;m.post(r,{action:"ninja_table_wp_fct_add_to_cart",nonce:c,table_id:g,products:t}).done(f=>{f!=null&&f.success&&f.cart_html?(y.placeCartBar(g,f.cart_html,e),y.refreshFluentCart(),y.scheduleCartSync(),this._inCart&&t.forEach(v=>this._inCart.push(String(v.variation_id))),n&&(this._hasMarks=!0,n.addClass("added").removeClass("loading")),setTimeout(()=>{n&&n.removeClass("loading"),e&&e.prop("disabled",!1).removeData("processing")},1e3)):(n&&n.removeClass("loading"),e&&e.prop("disabled",!1).removeData("processing"))}).fail(()=>{n&&n.removeClass("loading"),e&&e.prop("disabled",!1).removeData("processing")})}}const q={"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#039;"};function M(_){return _==null?"":String(_).replace(/[&<>"']/g,t=>q[t])}const R=".nt_lightbox, [data-lity]";function T(_){if(typeof _!="string")return"";const t=_.trim();if(!t||t.charAt(0)==="#"||/["<>]/.test(t)||/^[^/?#]*&/.test(t))return"";const e=t.replace(/[\x00-\x20]+/g,"").match(/^([a-z][a-z0-9+.-]*):/i);return e&&["http","https"].indexOf(e[1].toLowerCase())===-1?"":t}function D(_){const t=typeof window<"u"?window.lity:void 0;if(typeof t!="function")return;_.preventDefault(),_.stopPropagation();const e=T(this.getAttribute("href"));e&&t(e)}const b=window.jQuery;class ${static init(t,e){this.$table=t,this.settings=e,this.appendStyles()}static createComparisonModal(t,e){if(t.length<2||t.length>5)return alert("Select 2–5 products");this.appendStyles();const n=`nt_cmp_${e.table_id}`;this.close(n),this.opener=document.activeElement,this.tableId=e.table_id;const a=`${n}_title`,r=e.i18n&&e.i18n.close||"Close",c=b(`
            <div id="${n}" class="nt_cmp_overlay">
                <div class="nt_cmp_content" role="dialog" aria-modal="true" aria-labelledby="${a}" tabindex="-1">
                    <div class="nt_cmp_header">
                        <h2 class="nt_cmp_title" id="${a}"></h2>
                        <button type="button" class="nt_cmp_close">
                            <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false">
                                <path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" fill="none"/>
                            </svg>
                        </button>
                    </div>
                    <div class="nt_cmp_body">
                        <div id="cmp_${n}" class="nt_cmp_loading">Loading comparison...</div>
                    </div>
                </div>
            </div>`);c.find(".nt_cmp_title").text(`Compare (${t.length})`),c.find(".nt_cmp_close").attr("aria-label",r),b("body").append(c);const g=c.find(".nt_cmp_content");g.find(".nt_cmp_close").trigger("focus"),setTimeout(()=>this.render(t,e,n),80),c.on("click",".nt_cmp_close",()=>this.close(n)),c.on("click",R,D),c.on("click",f=>f.target===f.currentTarget&&this.close(n)),b(document).on("keydown.cmp",f=>{if(f.key==="Escape"){if(b(".lity").length)return;this.close(n)}else if(f.key==="Tab"){if(b(".lity").length)return;this.trapFocus(f,g)}})}static trapFocus(t,e){const n=e.find('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])').filter(":visible");if(!n.length){t.preventDefault(),e.trigger("focus");return}const a=n[0],r=n[n.length-1];t.shiftKey&&(document.activeElement===a||document.activeElement===e[0])?(t.preventDefault(),r.focus()):!t.shiftKey&&document.activeElement===r&&(t.preventDefault(),a.focus())}static close(t){const e=b(`#${t}`);if(!e.length)return;e.remove(),b(document).off("keydown.cmp");let n=this.opener&&this.opener!==document.body?b(this.opener).filter(":visible:not(:disabled)"):b();!n.length&&this.tableId&&(n=b(`.foo_table_${this.tableId}, .dt_table_${this.tableId}`).find(".ninja-compare-checkbox:visible").first()),n.trigger("focus"),this.opener=null}static render(t,e,n){let a=`
            <div class="cmp_wrap">
                <table class="nt_cmp_table" style="--nt-cmp-cols: ${t.length}">
                    <thead>
                        <tr>
                            <th class="prop">Feature</th>
                            ${t.map(r=>`<th>Product ${t.indexOf(r)+1}</th>`).join("")}
                        </tr>
                    </thead>
                    <tbody>`;(e.columns||[]).forEach(r=>{!r.visible||r.key.includes("editing")||t.some(c=>c[r.key])&&(a+=`<tr data-is_compare_row="true">
                                <td class="prop">${r.title}</td>`,t.forEach(c=>{const g=c.cart.product_id,f=c[r.key]||"",v=/buy|add_to_cart/.test(r.key)?"act":/quantity/.test(r.key)?"qty":/image/.test(r.key)?"img":/price/.test(r.key)?"price":"val";a+=`<td class="${v}" data-pid="${M(g)}" data-key="${M(r.key)}">${f}</td>`}),a+="</tr>")}),a+=`</tbody>
                </table>
            </div>`,b(`#cmp_${n}`).removeClass("nt_cmp_loading").html(a),this.bindEvents(b(`#${n}`),e)}static bindEvents(t,e){const n=t.find(".nt_cmp_table");y.init(n,e)}static appendStyles(){b("#nt_cmp_style").length||b("head").append(`
            <style id="nt_cmp_style">
                .nt_cmp_overlay {
                    --nt-cmp-bg: #fff;
                    --nt-cmp-text: #1d2327;
                    --nt-cmp-muted: #646970;
                    --nt-cmp-border: #e9ebee;
                    --nt-cmp-hover: #f3f4f6;
                    --nt-cmp-focus: #2271b1;
                    position: fixed;
                    inset: 0;
                    z-index: 9989; /* below the lity lightbox (9990) opened from inside */
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    padding: 16px;
                    box-sizing: border-box;
                    background: rgba(17, 24, 39, .55);
                    animation: ntCmpFade .16s ease-out;
                }

                .nt_cmp_overlay .nt_cmp_content {
                    display: flex;
                    flex-direction: column;
                    width: min(1200px, 100%);
                    max-height: min(90vh, 960px);
                    overflow: hidden;
                    background: var(--nt-cmp-bg);
                    color: var(--nt-cmp-text);
                    border-radius: 14px;
                    box-shadow: 0 24px 48px -12px rgba(0, 0, 0, .28), 0 0 0 1px rgba(0, 0, 0, .04);
                    text-align: start;
                    animation: ntCmpPop .18s ease-out;
                }

                .nt_cmp_overlay .nt_cmp_header {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    gap: 16px;
                    flex-shrink: 0;
                    padding: 16px 16px 16px 24px;
                    border-bottom: 1px solid var(--nt-cmp-border);
                }

                .nt_cmp_overlay h2.nt_cmp_title {
                    margin: 0;
                    padding: 0;
                    font-size: 18px;
                    font-weight: 600;
                    line-height: 1.3;
                    color: var(--nt-cmp-text);
                }

                .nt_cmp_overlay button.nt_cmp_close {
                    flex: none;
                    display: inline-flex;
                    align-items: center;
                    justify-content: center;
                    width: 32px;
                    height: 32px;
                    margin: 0;
                    padding: 0;
                    border: 0;
                    border-radius: 50%;
                    background: var(--nt-cmp-hover);
                    color: var(--nt-cmp-muted);
                    cursor: pointer;
                    box-shadow: none;
                    transition: background-color .15s, color .15s;
                }

                .nt_cmp_overlay button.nt_cmp_close:hover {
                    background: #e5e7eb;
                    color: var(--nt-cmp-text);
                }

                /* No ring on mouse open (themes add one on :focus); keyboard keeps :focus-visible. */
                .nt_cmp_overlay button.nt_cmp_close:focus,
                .nt_cmp_overlay .nt_cmp_content:focus {
                    outline: none;
                    box-shadow: none;
                }

                .nt_cmp_overlay button.nt_cmp_close:focus-visible {
                    outline: 2px solid var(--nt-cmp-focus);
                    outline-offset: 2px;
                }

                /* One scroll box for both axes, so the sticky header row and label column work. */
                .nt_cmp_overlay .nt_cmp_body {
                    flex: 1;
                    min-height: 0;
                    padding-bottom: 12px; /* no footer: keep the last row off the card edge */
                    overflow: auto;
                    overscroll-behavior: contain;
                }

                .nt_cmp_overlay .nt_cmp_loading {
                    padding: 40px 24px;
                    text-align: center;
                    color: var(--nt-cmp-muted);
                }

                .nt_cmp_overlay table.nt_cmp_table {
                    width: 100%;
                    min-width: calc(180px + var(--nt-cmp-cols, 3) * 200px);
                    table-layout: fixed; /* equal-width product columns regardless of content */
                    margin: 0;
                    border: 0;
                    border-collapse: separate;
                    border-spacing: 0;
                    background: transparent;
                    font-size: 15px;
                    line-height: 1.55;
                }

                .nt_cmp_overlay .nt_cmp_table th,
                .nt_cmp_overlay .nt_cmp_table td {
                    padding: 14px 16px;
                    border: 0;
                    border-bottom: 1px solid var(--nt-cmp-border);
                    background: var(--nt-cmp-bg) !important; /* themes stripe table rows */
                    color: inherit;
                    text-align: start;
                    vertical-align: top;
                    overflow-wrap: anywhere;
                }

                .nt_cmp_overlay .nt_cmp_table th + th,
                .nt_cmp_overlay .nt_cmp_table td + td {
                    border-inline-start: 1px solid var(--nt-cmp-border);
                }

                .nt_cmp_overlay .nt_cmp_table thead th {
                    position: sticky;
                    top: 0;
                    z-index: 2;
                    font-size: 13px;
                    font-weight: 600;
                    color: var(--nt-cmp-text);
                }

                .nt_cmp_overlay .nt_cmp_table .prop {
                    width: 180px;
                    position: sticky;
                    inset-inline-start: 0;
                    z-index: 1;
                    font-size: 13px;
                    font-weight: 500;
                    color: var(--nt-cmp-muted);
                }

                .nt_cmp_overlay .nt_cmp_table thead th.prop {
                    z-index: 3;
                }

                .nt_cmp_overlay .nt_cmp_table tbody tr:hover td {
                    background: #fafafb !important;
                }

                .nt_cmp_overlay .nt_cmp_table .price {
                    font-weight: 600;
                }

                .nt_cmp_overlay .nt_cmp_table .img img {
                    max-width: 96px;
                    max-height: 96px;
                    object-fit: cover;
                    border-radius: 6px;
                }

                .nt_cmp_overlay .nt_cmp_table .qty input {
                    width: 72px;
                    padding: 6px 8px;
                    text-align: center;
                    border: 1px solid #dcdfe4;
                    border-radius: 6px;
                }

                .nt_cmp_overlay .nt_cmp_table .act a.loading,
                .nt_cmp_overlay .nt_cmp_table .act button.loading {
                    opacity: .7;
                    cursor: not-allowed;
                }

                @keyframes ntCmpFade { from { opacity: 0; } }
                @keyframes ntCmpPop { from { opacity: 0; transform: translateY(8px) scale(.98); } }

                @media (prefers-reduced-motion: reduce) {
                    .nt_cmp_overlay,
                    .nt_cmp_overlay .nt_cmp_content { animation: none; }
                }

                @media (max-width: 600px) {
                    .nt_cmp_overlay {
                        padding: 12px;
                    }

                    .nt_cmp_overlay .nt_cmp_header {
                        padding: 12px 12px 12px 18px;
                    }

                    .nt_cmp_overlay table.nt_cmp_table {
                        min-width: calc(120px + var(--nt-cmp-cols, 3) * 160px);
                        font-size: 14px;
                    }

                    .nt_cmp_overlay .nt_cmp_table th,
                    .nt_cmp_overlay .nt_cmp_table td {
                        padding: 12px;
                    }

                    .nt_cmp_overlay .nt_cmp_table .prop {
                        width: 120px;
                    }

                }
            </style>
        `)}}jQuery(document).ready(_=>{const e={},n={},a=i=>{var o,s;return(s=(o=i.attr("class"))==null?void 0:o.match(/nt_row_id_(\S+)/))==null?void 0:s[1]},r=i=>{const o=window.FooTable&&FooTable.get(i);if(o)return o.rows.all.map(s=>({$el:s.$el,value:s.value}));if(_.fn.dataTable&&_.fn.dataTable.isDataTable(i)){const s=i.DataTable();return s.rows().indexes().toArray().map(d=>({$el:_(s.row(d).node()),value:s.row(d).data()})).filter(d=>d.$el.length)}return[]},c=i=>i.find("tbody tr:visible").map((o,s)=>{const d=_(s),l=a(d);return l&&d.find(".ninja-compare-checkbox:checked").length?l:null}).get().filter(Boolean),g=(i,o)=>{var d,l;if(o.provider!=="wp_fct"||((l=(d=o.settings)==null?void 0:d.appearance_settings)==null?void 0:l.show_bulk_actions)!=="yes")return;$.init(i,o);const s=o.table_id;e[s]=[],n[s]=!1,f(i,s,o),v(i,s),e[s]=c(i),w(i,s)},f=(i,o,s)=>{const l=i.closest(".ninja_table_wrapper").find(".ninja-bulk-actions-tr");l.length&&(l.off("change.bulk").off("click.bulk"),l.on("change.bulk",".ninja-bulk-action-select",function(){const p=_(this).val();_(this).data("action",p),C(i,o,p)}),l.on("click.bulk",".ninja-bulk-apply-btn",function(){const p=l.find(".ninja-bulk-action-select").data("action");if(!p||!e[o].length)return;const h=j(i,o);if(p==="compare")$.createComparisonModal(h,s),k(i,o);else if(p==="add_to_cart"){const u=h.map(x=>x.cart);y._ajaxAdd(u,null,"",s),k(i,o)}}),l.find(".ninja-bulk-apply-btn").attr("data-table-id",o))},v=(i,o)=>{i.off("change.bulk").on("change.bulk",".ninja-compare-checkbox",function(){if(n[o])return;const s=_(this),d=s.closest("tr");if(!a(d))return s.prop("checked",!1);const p=i.find(".ninja-compare-checkbox:checked").length;if(s.prop("checked")&&p>20){s.prop("checked",!1);return}e[o]=c(i),w(i,o)}),i.off("click.toggle").on("click.toggle",".ninja-compare-checkbox-toggle",function(s){s.stopPropagation();const d=_(this);setTimeout(()=>{const l=d.prop("checked"),p=i.find("tbody tr:visible").filter((h,u)=>a(_(u)));if(n[o]=!0,p.find(".ninja-compare-checkbox").prop("checked",!1),l&&e[o].length<20){let h=0;p.each(function(){if(h>=20)return!1;const u=_(this).find(".ninja-compare-checkbox");u.is(":visible")&&(u.prop("checked",!0),h++)})}n[o]=!1,e[o]=c(i),w(i,o)},0)})},C=(i,o,s)=>{const d=r(i);d.length&&(n[o]=!0,d.forEach(l=>{const p=l.$el,h=p.find(".ninja-compare-checkbox");if(!h.length)return;const u=p.find(".nt_fct_variations_wrapper"),x=u.length>0,S=x&&u.find(".nt_fct_variations_select").val()||0,E=s==="add_to_cart"?!x||S&&parseInt(S,10)>0:!0;h.css("visibility",E?"visible":"hidden").prop("checked",E?h.prop("checked"):!1)}),n[o]=!1,e[o]=c(i),w(i,o))},j=(i,o)=>{const s=[];return r(i).forEach(d=>{var A;const l=a(d.$el);if(!e[o].includes(l))return;const p=I=>h.find(I).length?h.find(I):h.next().find(I),h=d.$el,u=p(".nt_fct_add_cart_wrapper .nt_button"),x=parseInt(u.attr("data-product_id"))||0,S=parseInt(u.attr("data-variation_id")||0,10),E=parseInt(u.attr("data-quantity")||1,10),B={product_id:x,variation_id:S,quantity:E},z=(A=h.attr("class").match(/nt_row_id_(\S+)/))==null?void 0:A[1];s.push({cart:B,row_id:z,...d.value})}),s},k=(i,o)=>{n[o]=!0,i.find(".ninja-compare-checkbox").prop("checked",!1),n[o]=!1,e[o]=[],w(i,o)},w=(i,o)=>{const s=i.closest(".ninja_table_wrapper"),d=i.find(".ninja-compare-checkbox-toggle"),l=i.find("tbody tr:visible .ninja-compare-checkbox"),p=l.filter(":checked").length,h=l.length;d.prop({indeterminate:p>0&&p<h&&p<20,checked:p>0&&(p>=20||p===h)});const u=e[o].length>0,x=s.find(".ninja-bulk-action-select").data("action");s.find(".ninja-bulk-action-select").prop("disabled",!u),s.find(".ninja-bulk-apply-btn").prop("disabled",!u||!x)};_(document).on("ninja_table_loaded",(i,o,s)=>{try{g(o,s)}catch(d){console.error("Bulk Compare Init Error:",d)}})})})();
