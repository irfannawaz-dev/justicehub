@if($parents !== null)
    <select name="parent_value" class="inp">
        <option value="">{{ $parentHeading === 'Ombudsman' ? 'All Ombudsmen' : 'All primary pathways' }}</option>
        @foreach($parents as $parent)
            <option value="{{ $parent['value'] }}">{{ $parent['label'] }}</option>
        @endforeach
    </select>
@else
    <input name="parent_value" class="inp" maxlength="100">
@endif
