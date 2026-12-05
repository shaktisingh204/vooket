import { Route, Routes } from 'react-router-dom';
import { RequireAuth } from '@/components/guards/require-auth';
import { Shell } from '@/components/layout/Shell';
import { LoginPage } from '@/pages/login';
import { DashboardPage } from '@/pages/dashboard';
import { UsersPage } from '@/pages/users';
import { VendorsPage } from '@/pages/vendors';
import { RidersPage } from '@/pages/riders';
import { DeliveryPartnersPage } from '@/pages/delivery-partners';
import { RestaurantsPage } from '@/pages/restaurants';
import { StoresPage } from '@/pages/stores';
import { DarkStoresPage } from '@/pages/dark-stores';
import { ProductsPage } from '@/pages/products';
import { CategoriesPage } from '@/pages/categories';
import { OrdersPage } from '@/pages/orders';
import { SupportTicketsPage } from '@/pages/support-tickets';
import { PayoutsPage } from '@/pages/payouts';
import { SettlementsPage } from '@/pages/settlements';
import { DispatchLogsPage } from '@/pages/dispatch-logs';
import { CouponsPage } from '@/pages/coupons';
import { BannersPage } from '@/pages/banners';
import { FeatureFlagsPage } from '@/pages/feature-flags';
import { RolesPage } from '@/pages/roles';
import { SettingsPage } from '@/pages/settings';
import { FareRulesPage } from '@/pages/fare-rules';
import { ZonesPage } from '@/pages/zones';
import { AreaRequestsPage } from '@/pages/area-requests';
import { ZoneDeliveryConfigurationsPage } from '@/pages/zone-delivery-configurations';
import { IntegrationsPage } from '@/pages/integrations';
import { WebhooksPage } from '@/pages/webhooks';
import { NotFoundPage } from '@/pages/not-found';
import { UserDetailPage } from '@/pages/user-detail';
import { DriverDetailPage } from '@/pages/driver-detail';
import { DeliveryPartnerDetailPage } from '@/pages/delivery-partner-detail';
import { TaxRulesPage } from '@/pages/tax-rules';
import { RidesPage } from '@/pages/rides';
import { PaymentsPage } from '@/pages/payments';
import { RefundsPage } from '@/pages/refunds';
import { SosIncidentsPage } from '@/pages/sos-incidents';
import { AuditLogsPage } from '@/pages/audit-logs';
import { CommissionRulesPage } from '@/pages/commission-rules';
import { PricingMarkupPage } from '@/pages/pricing-markup';
import { DarkStoreProductsPage } from '@/pages/dark-store-products';
import { ReportsPage } from '@/pages/reports';
import { ReportMetricPage } from '@/pages/report-metric';
import { CustomerReviewsPage } from '@/pages/customer-reviews';
import { LiveMapPage } from '@/pages/live-map';
import { StaffPage } from '@/pages/staff';
import { StaffDetailPage } from '@/pages/staff-detail';
import { StaffTasksPage } from '@/pages/staff-tasks';
import { StaffReportsPage } from '@/pages/staff-reports';
import { MyTasksPage } from '@/pages/my-tasks';
import { VendorDetailPage } from '@/pages/vendor-detail';
import { VendorApprovalsPage } from '@/pages/vendor-approvals';
import { VendorPenaltiesPage } from '@/pages/vendor-penalties';
import { VendorPenaltyRulesPage } from '@/pages/vendor-penalty-rules';
import { PartnerPenaltiesPage } from '@/pages/partner-penalties';
import { PartnerPenaltyReasonsPage } from '@/pages/partner-penalty-reasons';
import { ReferralsPage } from '@/pages/referrals';
import { PartnerReferralsPage } from '@/pages/partner-referrals';
import { CustomerReferralsPage } from '@/pages/customer-referrals';
import { RanksPage } from '@/pages/ranks';
import { Round4ConsolePage } from '@/pages/round4-console';

export default function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route
        element={
          <RequireAuth>
            <Shell />
          </RequireAuth>
        }
      >
        <Route path="/" element={<DashboardPage />} />
        <Route path="/users" element={<UsersPage />} />
        <Route path="/users/:id" element={<UserDetailPage />} />
        <Route path="/vendors" element={<VendorsPage />} />
        <Route path="/vendors/:id" element={<VendorDetailPage />} />
        <Route path="/vendor-approvals" element={<VendorApprovalsPage />} />
        <Route path="/vendor-penalties" element={<VendorPenaltiesPage />} />
        <Route path="/vendor-penalty-rules" element={<VendorPenaltyRulesPage />} />
        <Route path="/partner-penalties" element={<PartnerPenaltiesPage />} />
        <Route path="/partner-penalty-reasons" element={<PartnerPenaltyReasonsPage />} />
        <Route path="/referrals" element={<ReferralsPage />} />
        <Route path="/partner-referrals" element={<PartnerReferralsPage />} />
        <Route path="/customer-referrals" element={<CustomerReferralsPage />} />
        <Route path="/ranks" element={<RanksPage />} />
        <Route path="/riders" element={<RidersPage />} />
        <Route path="/riders/:id" element={<DriverDetailPage />} />
        <Route path="/delivery-partners" element={<DeliveryPartnersPage />} />
        <Route path="/delivery-partners/:id" element={<DeliveryPartnerDetailPage />} />
        <Route path="/restaurants" element={<RestaurantsPage />} />
        <Route path="/stores" element={<StoresPage />} />
        <Route path="/dark-stores" element={<DarkStoresPage />} />
        <Route path="/dark-stores/:id/products" element={<DarkStoreProductsPage />} />
        <Route path="/tax-rules" element={<TaxRulesPage />} />
        <Route path="/commission-rules" element={<CommissionRulesPage />} />
        <Route path="/pricing-markup" element={<PricingMarkupPage />} />
        <Route path="/products" element={<ProductsPage />} />
        <Route path="/categories" element={<CategoriesPage />} />
        <Route path="/orders" element={<OrdersPage />} />
        <Route path="/support-tickets" element={<SupportTicketsPage />} />
        <Route path="/payouts" element={<PayoutsPage />} />
        <Route path="/settlements" element={<SettlementsPage />} />
        <Route path="/dispatch-logs" element={<DispatchLogsPage />} />
        <Route path="/coupons" element={<CouponsPage />} />
        <Route path="/banners" element={<BannersPage />} />
        <Route path="/feature-flags" element={<FeatureFlagsPage />} />
        <Route path="/roles" element={<RolesPage />} />
        <Route path="/fare-rules" element={<FareRulesPage />} />
        <Route path="/zones" element={<ZonesPage />} />
        <Route path="/area-requests" element={<AreaRequestsPage />} />
        <Route path="/zone-delivery-configurations" element={<ZoneDeliveryConfigurationsPage />} />
        <Route path="/settings" element={<SettingsPage />} />
        <Route path="/integrations" element={<IntegrationsPage />} />
        <Route path="/webhooks" element={<WebhooksPage />} />
        <Route path="/rides" element={<RidesPage />} />
        <Route path="/payments" element={<PaymentsPage />} />
        <Route path="/refunds" element={<RefundsPage />} />
        <Route path="/sos-incidents" element={<SosIncidentsPage />} />
        <Route path="/audit-logs" element={<AuditLogsPage />} />
        <Route path="/reports" element={<ReportsPage />} />
        <Route path="/reports/metric/:metric" element={<ReportMetricPage />} />
        <Route path="/customer-reviews" element={<CustomerReviewsPage />} />
        <Route path="/live-map" element={<LiveMapPage />} />
        <Route path="/staff" element={<StaffPage />} />
        <Route path="/staff/:id" element={<StaffDetailPage />} />
        <Route path="/staff-tasks" element={<StaffTasksPage />} />
        <Route path="/staff-reports" element={<StaffReportsPage />} />
        <Route path="/my-tasks" element={<MyTasksPage />} />
        <Route path="/round4" element={<Round4ConsolePage />} />
        <Route path="/round4/:tab" element={<Round4ConsolePage />} />
        <Route path="*" element={<NotFoundPage />} />
      </Route>
    </Routes>
  );
}