# Supervisor transfer assignment

After accepting an incoming transfer, the destination supervisor can choose an active LTO Staff member in the same area or **Myself**. Acceptance can also leave the unit unassigned; unassigned accepted units are available to supervisors for allocation.

Open **Transfers > Transfer History**, select the accepted transfer, and use **Assign transfer** or **Reassign**. **Undo last assignment** restores the previous recipient; undoing the first assignment returns the transfer to unassigned. Undo changes the assignment and access only, preserving the accepted transfer and original creator. An inactive or deleted recipient cannot be restored; choose an active recipient instead.

Only the assigned staff member has operational access to the accepted unit. Other staff cannot find it on dashboards, tables, search, exports, direct vehicle pages, registration requests, or destination transfer documents. Existing supervisor oversight and administrative and dealer permissions remain in effect. Reassignment updates access to existing registration requests without replacing the original requester. Full request access still requires access to every linked unit, so allocate all units of a grouped request to the same staff member when staff must process the complete request.

Assignments are restricted to the current accepted transfer in the vehicle's current area. Resolve any pending outgoing transfer before reassigning or undoing. A later accepted transfer supersedes all earlier assignments, including when the unit returns to a former area. Stale forms are rejected instead of overwriting a newer assignment.

Run `php artisan migrate` on other installations to add the assignment columns. Existing accepted transfers start unassigned and require supervisor allocation before staff can access them.

Focused checks: `php artisan test --compact tests/Feature/SupervisorTransferAssignmentTest.php tests/Feature/AcceptedTransferStaffVisibilityTest.php tests/Feature/AreaTransferExportTest.php tests/Feature/RestoreTransferredVehiclesForRequestTest.php`.
