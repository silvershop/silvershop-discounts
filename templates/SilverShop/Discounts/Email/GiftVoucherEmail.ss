<%-- The gift voucher email: the code, its value and the date it must be used by. Rides core's shared shop-email shell
     (SilverShop\Includes\OrderEmailHeader / OrderEmailFooter), so it has the same header, footer and look as the other
     shop emails; overriding the shell restyles them all. --%>
<% include SilverShop\Includes\OrderEmailHeader Modifier="gift-voucher" %>
                        <tr>
                            <th class="silvershop-email__title-cell" scope="col" colspan="2">
                                <% if $SiteConfig.ShopEmailBrand %>$SiteConfig.ShopEmailBrand<% else %><span class="silvershop-email__brand">$SiteConfig.Title</span><% end_if %>
                                <h1 class="silvershop-email__title silvershop-gift-voucher-email__intro"><%t SilverShop\Discounts\Model\GiftVoucherOrderItem.EmailIntro "Here is your gift voucher" %></h1>
                            </th>
                        </tr>
                        <tr>
                            <td class="silvershop-email__intro silvershop-typography silvershop-gift-voucher-email" colspan="2">
                                <% with $Coupon %>
                                    <div class="silvershop-gift-voucher" style="margin:0 0 14px;padding:16px 18px;border:1px solid #e5e5e5;background:#f8f8f8;">
                                        <p class="silvershop-gift-voucher__code" style="margin:0 0 6px;"><%t SilverShop\Discounts\Model\GiftVoucherOrderItem.EmailCode "Code" %>: <strong class="silvershop-gift-voucher__code-value" style="font-size:22px;letter-spacing:0.04em;">$Code</strong></p>
                                        <% if $Type = 'Percent' %>
                                            <p class="silvershop-gift-voucher__amount silvershop-gift-voucher__amount--percent" style="margin:0;"><%t SilverShop\Discounts\Model\GiftVoucherOrderItem.EmailPercent "Percent" %>: $Percent.Nice</p>
                                        <% else %>
                                            <p class="silvershop-gift-voucher__amount silvershop-gift-voucher__amount--fixed" style="margin:0;"><%t SilverShop\Discounts\Model\GiftVoucherOrderItem.EmailAmount "Amount" %>: $Amount.Nice</p>
                                        <% end_if %>
                                    </div>
                                    <% if $EndDate %>
                                        <p class="silvershop-gift-voucher__expiry"><%t SilverShop\Discounts\Model\GiftVoucherOrderItem.EmailExpiry "This voucher must be used by {date}" date=$EndDate.Long %></p>
                                    <% end_if %>
                                <% end_with %>
                            </td>
                        </tr>
<% include SilverShop\Includes\OrderEmailFooter %>
