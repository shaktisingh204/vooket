/**
 * Label for the delivery GST bill line. When the admin option "Apply delivery
 * GST to weather surcharge" was on for this bill, the weather surcharge is
 * part of the GST base and the label says so.
 */
export function deliveryGstLabel(percent: number | string | null | undefined, coversWeatherSurcharge: boolean): string {
  const rate = Number(percent ?? 0);
  const base = coversWeatherSurcharge ? 'GST on delivery & weather' : 'Delivery GST';
  return rate > 0 ? `${base} (${rate}%)` : base;
}

/** Whether a placed order's delivery GST also covers its weather surcharge. */
export function orderGstCoversWeather(meta: Record<string, unknown> | null | undefined): boolean {
  const pricing = meta?.delivery_pricing as { weather_surcharge_gst_included?: unknown } | undefined;
  return pricing?.weather_surcharge_gst_included === true;
}
