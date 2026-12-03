@include('rfp.pdf', array_merge(app(\App\Services\RfpPdf::class)->viewData($rfp), ['browserPrint' => true]))
