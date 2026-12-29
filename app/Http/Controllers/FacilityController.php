<?php

namespace App\Http\Controllers;

use App\Models\Facility;
use App\Models\Membership;
use App\Models\SlotBooking;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

// F16 Facility Time Slot Booking
class FacilityController extends Controller
{
    // Everyone in the mess: the facilities and their own coming bookings
    public function index(Request $request)
    {
        $membership = $this->membership($request);

        $facilities = $membership->mess->facilities()->orderBy('name')->get();
        $myBookings = SlotBooking::booked()
            ->where('membership_id', $membership->id)
            ->where('ends_at', '>', now())
            ->with('facility')
            ->orderBy('starts_at')
            ->get();

        return view('facilities.index', compact('membership', 'facilities', 'myBookings'));
    }

    // Manager: add a facility such as a laundry or a reading room
    public function store(Request $request)
    {
        $messId = $this->membership($request)->mess_id;

        $data = $request->validate([
            'name'         => ['required', 'string', 'min:2', 'max:100',
                               Rule::unique('facilities')->where('mess_id', $messId)],
            'open_time'    => ['required', 'date_format:H:i'],
            'close_time'   => ['required', 'date_format:H:i', 'after:open_time'],
            'slot_minutes' => ['required', 'integer', Rule::in(array_keys(Facility::SLOT_LENGTHS))],
            'max_per_day'  => ['required', 'integer', 'min:1', 'max:10'],
        ], [
            'name.unique'      => 'This mess already has a facility with that name.',
            'close_time.after' => 'The closing time must be after the opening time.',
            'slot_minutes.in'  => 'Choose a valid slot length.',
        ]);

        $facility = new Facility($data + ['mess_id' => $messId]);

        if ($facility->slotsFor(today())->isEmpty()) {
            return back()->withInput()
                ->withErrors(['slot_minutes' => 'The opening hours are too short for one slot.']);
        }

        $facility->save();

        return redirect()->route('facilities.index')->with('success', "{$facility->name} added.");
    }

    // Everyone in the mess: free and booked slots of one day
    public function show(Request $request, Facility $facility)
    {
        $this->ensureOwnFacility($request, $facility);

        $lastDay = today()->addDays(Facility::MAX_DAYS_AHEAD);
        $dateIsValid = validator($request->only('date'), [
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:' . $lastDay->toDateString()],
        ])->passes();
        $date = $dateIsValid ? Carbon::parse($request->date) : today();   // a wrong date shows today

        return view('facilities.show', [
            'membership' => $this->membership($request),
            'facility'   => $facility,
            'date'       => $date,
            'lastDay'    => $lastDay,
            'schedule'   => $facility->scheduleFor($date),
        ]);
    }

    // Any member: book a free slot
    public function book(Request $request, Facility $facility)
    {
        $this->ensureOwnFacility($request, $facility);

        $data = $request->validate(['starts_at' => ['required', 'date_format:Y-m-d H:i']]);
        $start = Carbon::createFromFormat('Y-m-d H:i', $data['starts_at'])->startOfMinute();

        if ($problem = $facility->book($this->membership($request), $start)) {
            return back()->with('error', $problem);
        }

        return redirect()
            ->route('facilities.show', [$facility, 'date' => $start->toDateString()])
            ->with('success', "{$facility->name} booked for {$start->format('d M, H:i')}.");
    }

    // The member who booked it (or the manager): cancel before the slot starts
    public function cancel(Request $request, SlotBooking $slotBooking)
    {
        $membership = $this->membership($request);
        $this->ensureOwnFacility($request, $slotBooking->facility);

        if (! $membership->isManager() && $slotBooking->membership_id != $membership->id) {
            abort(403, 'Only the person who booked it or the manager can cancel this booking.');
        }

        return $slotBooking->cancel()
            ? back()->with('success', 'Booking cancelled. The slot is free again.')
            : back()->with('error', 'This booking has started or was already cancelled.');
    }

    // Manager: stop or allow new bookings, e.g. while a machine is broken
    public function toggle(Request $request, Facility $facility)
    {
        $this->ensureOwnFacility($request, $facility);

        $facility->update(['is_open' => ! $facility->is_open]);

        return back()->with('success', $facility->name . ($facility->is_open ? ' is open for booking.' : ' is closed for new bookings.'));
    }

    // The routes use EnsureActiveMembership or EnsureManager, so a membership always exists here
    private function membership(Request $request): Membership
    {
        return $request->user()->activeMembership;
    }

    // Members only touch facilities of their own mess
    private function ensureOwnFacility(Request $request, Facility $facility): void
    {
        if ($facility->mess_id != $this->membership($request)->mess_id) {
            abort(404);
        }
    }
}
