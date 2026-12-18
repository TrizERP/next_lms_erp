@include('../includes.headcss')
@include('../includes.header')
@include('../includes.sideNavigation')


<div id="page-wrapper">
    <div class="container-fluid">
        <div class="row bg-title">            
            <div class="col-lg-3 col-md-4 col-sm-4 col-xs-12">                
                <h4 class="page-title">Student Mapping</h4>            
            </div>                    
        </div>
        <div class="card">
            <div class="panel-body white-box">
                @if ($message = Session::get('success'))
                <div class="alert alert-success alert-block">
                    <button type="button" class="close" data-dismiss="alert">×</button>
                    <strong>{{ $message }}</strong>
                </div>
                @endif
                <div class="">
                    <div class="form-group">
                        <label>Mapping status:</label>
                        <select id="mappingStatusFilter" class="form-control" style="display:inline-block; width:auto;">
                            <option value="all">All</option>
                            <option value="mapped">Mapped</option>
                            <option value="not_mapped">Not mapped</option>
                        </select>
                    </div>
                    @php
                    if(isset($data['stu_data'])){
                    @endphp
                    <form action="{{ route('map_student.store') }}" enctype="multipart/form-data" method="post">
                        {{ method_field("POST") }}
                        {{csrf_field()}}
                
                        <div class="table-responsive">
                            <table class="table table-bordered" id="example">
                                <tr>
                                    <th><input id="checkall" onchange="checkAll(this);" type="checkbox"></th>
                                    <th>Sr. No.</th>
                                    <th>Student Name</th>
                                    <th>Std/Div</th>
                                    <th>Enrollment No.</th>
                                    <th>Mobile</th>
                                    <th style="max-width:120px !important">Address</th>
                                    <th>From Shift</th>
                                    <th>From Bus</th>
                                    <th>From</th>
@if(session()->get('sub_institute_id') != 61)
                                    <th>Distance</th>
                                    <th>Amount</th>
@else
                                    <th>Start Date</th>
                                    <th>End Date</th>
@endif                                    
                                    <th>To Shift</th>
                                    <th>To Bus</th>
                                    <th>To</th>
                                </tr>
                                @php
                                $arr = $data['stu_data'];
                                foreach ($arr as $id=>$col_arr){
                                @endphp
                                <tr>
                                    <td><input type="checkbox" name="@php echo 'values['.$col_arr['student_id'].'][ckbox]'; @endphp" class="ckbox1">  </td>
                                    <td>{{ $id+1 }}</td>
                                    <td>
                                        {{-- $col_arr['name'] --}}
                                        {{App\Helpers\sortStudentName($col_arr['name'])}}
                                    </td>
                                    <td>{{$col_arr['std-div']}}</td>
                                    <td>{{$col_arr['enrollment_no']}}</td>
                                    <td class="{{ $col_arr['from_shift_id'] }}">@php echo $col_arr['mobile']; @endphp</td>
                                    <td style="max-width:120px !important">{{$col_arr['address']}}</td>
                                    <td>
                                        <select name="values[{{$col_arr['student_id']}}][from_shift]" disabled="true" id="from_shift" data-from_shift="{{$col_arr['from_shift_id']}}" class="form-control from_shift from_shift_{{$col_arr['student_id']}}" required>
                                            <option value="">--Select--</option>
                                            @foreach ($col_arr['ddShift'] as $id => $arr) 
                                                <option @if($arr->id == $col_arr['from_shift_id']) selected @endif value='{{$arr->id}}' data-fromshiftkm="{{$arr->km_amount}}" data-fromshiftrate="{{$arr->shift_rate}}" data-stud="{{$col_arr['student_id']}}">{{$arr->shift_title}}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td>
                                        <select name="values[{{$col_arr['student_id']}}][from_bus]" disabled="true" id="from_bus" data-from_bus="$col_arr['from_bus_id']" class="from_bus form-control" required data-studentid="{{$col_arr['student_id']}}">
                                            <option value="">--Select--</option>
                                            @php
                                            foreach ($col_arr['ddFromBus'] as $id => $arr) {
                                                $selected = "";
                                                if ($id == $col_arr['from_bus_id'])
                                                    $selected = "selected=selected";
                                                echo "<option $selected value='$id'>$arr</option>";
                                            }
                                            @endphp
                                        </select>
                                        <span class="remain_capacity_success"></span>
                                    </td>
                                    <td>
                                        <select name="values[{{ $col_arr['student_id'] }}][from_stop]" disabled="true" id="from_stop" class="from_stop form-control" required data-studentid="{{$col_arr['student_id']}}">
                                            <option value="">--Select--</option>
                                            @php
                                            foreach ($col_arr['ddFrom'] as $id => $arr) {
                                                $selected = "";
                                                if ($id == $col_arr['from_stop'])
                                                    $selected = "selected=selected";
                                                echo "<option $selected value='$id'>$arr</option>";
                                            }
                                            @endphp
                                        </select>
                                    </td>
@if(session()->get('sub_institute_id') != 61)                                    
                                    <td>
                                        <input type="text" class="form-control distance"  disabled="true"  name="values[{{ $col_arr['student_id'] }}][distance]" id="distance_{{ $col_arr['student_id'] }}" value="{{ $col_arr['distance']?? 1 }}" onkeyup="updateAmount({{$col_arr['student_id']}})">

                                        <input type="hidden" class="form-control shift_rate"  disabled="true" id="shift_rate_{{ $col_arr['student_id'] }}" value="{{ $col_arr['shift_rate']?? 1 }}" >

                                        <input type="hidden" class="form-control km_amount"  disabled="true" id="km_amount_{{ $col_arr['student_id'] }}" value="{{ $col_arr['km_amount']?? 1 }}" >
                                    </td>
                                    <td>
                                        <input type="text" class="form-control distance_amount" disabled="true" name="values[{{ $col_arr['student_id'] }}][distance_amount]" id="distance_amount_{{ $col_arr['student_id'] }}" value="{{ $col_arr['total_amount']?? 0}}" readonly>
                                        <!-- 20-02-2025 onload amount -->
                                        @if(isset($col_arr['total_amount']) && $col_arr['total_amount']!=0) <span style="font-size:0.8rem;color:green">Old :{{ $col_arr['total_amount']?? 0}}</span> @endif
                                    </td>
@else                                  
                                    <td>
                                        <input type="text" class="form-control mydatepicker start_date" disabled="true" name="values[{{ $col_arr['student_id'] }}][start_date]" id="start_date_{{ $col_arr['student_id'] }}" value="{{ $col_arr['start_date'] ?? '' }}" required>
                                    </td>
                                    <td>
                                        <input type="text" class="form-control mydatepicker end_date" disabled="true" name="values[{{ $col_arr['student_id'] }}][end_date]" id="end_date_{{ $col_arr['student_id'] }}" value="{{ $col_arr['end_date'] ?? '' }}">
                                    </td>
@endif                                    
                                    <td>
                                        <select name="values[{{$col_arr['student_id']}}][to_shift]" disabled="true" id="to_shift" class="form-control to_shift" required>
                                            <option value="">--Select--</option>
                                           
                                            @foreach ($col_arr['ddShift'] as $id => $arr)
                                                <option @if($arr->id == $col_arr['to_shift_id']) selected @endif value='{{$arr->id}}' data-toshiftkm="{{$arr->km_amount}}" data-toshiftrate="{{$arr->shift_rate}}">{{$arr->shift_title}}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td>
                                        <select name="values[{{$col_arr['student_id']}}][to_bus]" disabled="true" id="to_bus" class="to_bus form-control" required>
                                            <option value="">--Select--</option>
                                            @php
                                            foreach ($col_arr['ddToBus'] as $id => $arr) {
                                                $selected = "";
                                                if ($id == $col_arr['to_bus_id'])
                                                    $selected = "selected=selected";
                                                echo "<option $selected value='$id'>$arr</option>";
                                            }
                                            @endphp
                                        </select>
                                    </td>
                                    <td>
                                        <select name="values[{{$col_arr['student_id']}}][to_stop]" disabled="true" id="to_stop" class="to_stop form-control" required>
                                            <option value="">--Select--</option>
                                            @php
                                            foreach ($col_arr['ddTo'] as $id => $arr) {
                                                $selected = "";
                                                if ($id == $col_arr['to_stop'])
                                                    $selected = "selected=selected";
                                                echo "<option $selected value='$id'>$arr</option>";
                                            }
                                            @endphp
                                        </select>
                                    </td>
                                </tr>
                                @php
                                }
                                @endphp
                            </table>
                        </div>

                        <div class="w-100 d-block form-group">
                            <center>
                                <input type="submit" name="submit" value="Save" class="btn btn-success" >
                                &nbsp;&nbsp;&nbsp;&nbsp;
                                <button type="button" class="btn btn-danger" onclick="deleteSelectedStudents()">Delete</button>
                            </center>
                        </div>

                    </form>
                    @php
                    }else{
                    echo "No Student Found.";
                    }
                    @endphp
                </div>
                @if (count($errors) > 0)
                <div class="alert alert-danger">
                    <strong>Whoops!</strong> There were some problems with your input.<br><br>
                    <ul>
                        @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
                @endif
            </div>
        </div>
    </div>
</div>


@include('includes.footerJs')
<script>

    $(function () {
        $('#mappingStatusFilter').on('change', function() {
            var status = $(this).val();
            $('#example tbody tr').each(function() {
                var fromBus = $(this).find('.from_bus').val();
                var toBus = $(this).find('.to_bus').val();
                var isMapped = (fromBus && fromBus !== '') || (toBus && toBus !== '');
                
                if (status === 'all') {
                    $(this).show();
                } else if (status === 'mapped') {
                    $(this).toggle(isMapped);
                } else if (status === 'not_mapped') {
                    $(this).toggle(!isMapped);
                }
            });
        });

        var $tblChkBox = $("input:checkbox");
        $("#ckbCheckAll").on("click", function () {
            $($tblChkBox).prop('checked', $(this).prop('checked'));
        });
        $(".ckbox1").on("click", function () {
            var row = $(this).closest('tr');
            // make prop disabled true false wirh function disableInputs
           disableInputs(row);
        });

    });

    $('#example').on('change', '.from_shift', function () {
        var selectedValue = $(this).val();
        var row = $(this).closest('tr'); // get the row
        var from_bus = row.find('.from_bus'); // get the other select in the same row
        var from_stop = row.find('.from_stop'); // get the other select in the same row
        from_bus.empty();
        from_bus.append('<option value="">--Select--</option>');
        from_stop.empty();
        from_stop.append('<option value="">--Select--</option>');

        $.ajax({
            url: "/api/get-bus-list?shift_id=" + selectedValue,
            type: "GET",
            success: function (res) {
                if (res) {
                    from_bus.empty();
                    from_bus.append('<option value="">--Select--</option>');
                    $.each(res, function (key, value) {
                        from_bus.append('<option value="' + key + '">' + value + '</option>');
                    });
                }
            }

        });
    });

    $('#example').on('change', '.from_bus', function () {
        var targetMSG = $(this).parent().find('span');
        var selectedValue = $(this).val();

        //START SET from bus value in to bus combo box and trigger change event to load "to_stop" combo box
        
        var student_id = $(this).attr("data-studentid");
        to_bus_selectbox = "values["+student_id+"][to_bus]";        
        $("[name='"+to_bus_selectbox+"']").val(selectedValue);       
        $("[name='"+to_bus_selectbox+"']").trigger( "change" );
        //END SET from bus value in to bus combo box and trigger change event to load "to_stop" combo box

        var row = $(this).closest('tr'); // get the row

        var from_stop = row.find('.from_stop'); // get the other select in the same row
        var from_shift = row.find('.from_shift'); // get the other select in the same row
//        var to_stop = row.find('.to_stop'); // get the other select in the same row

        from_stop.empty();
        from_stop.append('<option value="">--Select--</option>');

        var from_busID = $(this).val();
        var from_shiftID = from_shift.val();

        if (from_busID && from_shiftID) {
            $.ajax({
                type: "GET",
                url: "/api/get-stop-list?bus_id=" + from_busID + "&shift_id=" + from_shiftID,
                success: function (res) {
                    if (res) {
                        from_stop.empty();
                        from_stop.append('<option value="">--Select--</option>');
                        $.each(res, function (key, value) {
                            from_stop.append('<option value="' + key + '">' + value + '</option>');
                        });
                    }
                }
            });

            // check remain capacity
            var checkRemainCapacityPath = "{{ route('ajaxCheckRemainCapacity') }}";
            $.ajax({
                type: "GET",
                url: checkRemainCapacityPath,
                data: "bus_id=" + from_busID + "&shift_id=" + from_shiftID,
                success: function (res) {
                    if ( res.status == 200 ) {
                        // console.log(res);
                        targetMSG.text('Total Capacity : '+ res.total_capacity +' / Remaining Capacity : '+ res.total_remain_capacity);

                        var textColor;
                        if ( res.total_remain_capacity > 0) {
                            textColor = 'green';
                        } else {
                            textColor = 'red';
                        }

                        targetMSG.css('color', textColor);
                      
                                                                                                               
                    }
                }
            });
        }
    });

    function updateAmount(stuId) {
        var shiftVal = $('.from_shift_'+stuId).val();
        if(shiftVal!=''){ // added if condition on 07-01-2025
            const distance = parseFloat($('#distance_'+stuId).val());
            const shiftRate = parseFloat($("#shift_rate_"+stuId).val());
            const kmAmount = parseFloat($("#km_amount_"+stuId).val());

            // Check if distance is zero
            const totalAmt = (distance === 0) ? 0 : shiftRate + (distance * kmAmount);

            $('#distance_amount_'+stuId).val(totalAmt.toFixed(2));
        }else{
            alert("Please select from shift first");
        }
        // added on 07-01-2025
    }

    $('#example').on('change', '.to_shift', function () {
        var selectedValue = $(this).val();
        var row = $(this).closest('tr'); // get the row
        var to_bus = row.find('.to_bus'); // get the other select in the same row
        var to_stop = row.find('.to_stop'); // get the other select in the same row
//        var to_stop = row.find('.to_stop'); // get the other select in the same row
        to_bus.empty();
        to_bus.append('<option value="">--Select--</option>');
        to_stop.empty();
        to_stop.append('<option value="">--Select--</option>');

        $.ajax({
            url: "/api/get-bus-list?shift_id=" + selectedValue,
            type: "GET",
            success: function (res) {
                if (res) {
                    to_bus.empty();
                    to_bus.append('<option value="">--Select--</option>');
                    $.each(res, function (key, value) {
                        to_bus.append('<option value="' + key + '">' + value + '</option>');
                    });
                }
            }


        });
    });
    $('#example').on('change', '.to_bus', function () {

        var selectedValue = $(this).val();
        var row = $(this).closest('tr'); // get the row

        var to_stop = row.find('.to_stop'); // get the other select in the same row
        var to_shift = row.find('.to_shift'); // get the other select in the same row
//        var to_stop = row.find('.to_stop'); // get the other select in the same row

        to_stop.empty();
        to_stop.append('<option value="">--Select--</option>');

        var to_busID = $(this).val();
        var to_shiftID = to_shift.val();

        if (to_busID && to_shiftID) {
            $.ajax({
                type: "GET",
                url: "/api/get-stop-list?bus_id=" + to_busID + "&shift_id=" + to_shiftID,
                success: function (res) {
                    if (res) {
                        to_stop.empty();
                        to_stop.append('<option value="">--Select--</option>');
                        $.each(res, function (key, value) {
                            to_stop.append('<option value="' + key + '">' + value + '</option>');
                        });
                    }
                }
            });
        }
    });

    $('#example').on('change', '.from_stop', function () {
        var selectedValue = $(this).val();
        //START SET from stop value in to stop combo box        
        var student_id = $(this).attr("data-studentid");        
        to_stop_selectbox = "values["+student_id+"][to_stop]";          
        $("[name='"+to_stop_selectbox+"']").val(selectedValue);           
        //END SET from stop value in to stop combo box
    });

   
    $('#example').on('change', '.from_shift', function () {
        // console.log('change event called');
        
        var selectedOption = $(this).find(':selected');
        getAmount(selectedOption);
    });
    // 20-02-2025 start onload fill amounts as per rate set
    $(document).ready(function () {
        $('.from_shift').each(function () {
            let selectedOption = $(this).find('option:selected'); // Get the selected option
            let selectedValue = selectedOption.val(); // Get selected value
            
            if (selectedValue) { // Check if any value is selected
                getAmount(selectedOption); // Pass the selected option element, not the value
            }
        });
    });

    function getAmount(selectedOption) {
        let studentId = selectedOption.data('stud'); // Get data-stud from selected option

        var km_amount = selectedOption.data("fromshiftkm"); // Get data-fromshiftkm
        var shift_rate = selectedOption.data("fromshiftrate"); // Get data-fromshiftrate

        $('#shift_rate_' + studentId).val(shift_rate);
        $('#km_amount_' + studentId).val(km_amount);

        var distance = $('#distance_' + studentId).val();
        // console.log(studentId + '= km:' + km_amount + ' & shift rate:' + shift_rate);

        if (km_amount && shift_rate && distance) { // Ensure values are not undefined
            var distance_amt = 0;
            if(distance!=0){
                distance_amt = (shift_rate + (distance * km_amount));
            }
            // console.log('onload distance amount:', distance_amt);
            $('#distance_amount_' + studentId).val(distance_amt);
        } else {
            console.log('Missing values: shift_rate, km_amount, or distance.');
        }
    }

    // 20-02-2025 ends

    // 22-02-2025
    function checkAll(ele) {
        var checkboxes = document.querySelectorAll('input[type="checkbox"]');

        checkboxes.forEach(function (checkbox) {
            checkbox.checked = ele.checked; 
            var row = checkbox.closest('tr'); // Get the closest row
            disableInputs($(row)); // Wrap row in jQuery before passing
        });
    }

    function deleteSelectedStudents() {
        var selectedStudents = [];
        $('.ckbox1:checked').each(function() {
            // Extract student_id from the checkbox name (values[student_id][ckbox])
            var name = $(this).attr('name');
            var match = name.match(/values\[(\d+)\]/);
            if (match) {
                selectedStudents.push(match[1]);
            }
        });

        if (selectedStudents.length === 0) {
            alert('Please select at least one student to delete.');
            return;
        }

        if (confirm('Are you sure you want to delete the mapping for ' + selectedStudents.length + ' student(s)?')) {
            // Create a hidden form for delete action
            var form = $('<form>', {
                action: '{{ route("map_student.bulk-delete") }}',
                method: 'POST'
            });

            // Add CSRF token
            form.append($('<input>', {
                type: 'hidden',
                name: '_token',
                value: '{{ csrf_token() }}'
            }));

            // Add method spoofing for DELETE
            form.append($('<input>', {
                type: 'hidden',
                name: '_method',
                value: 'DELETE'
            }));

            // Add delete_students array
            selectedStudents.forEach(function(studentId) {
                form.append($('<input>', {
                    type: 'hidden',
                    name: 'delete_students[]',
                    value: studentId
                }));
            });

            // Append form to body and submit
            form.appendTo('body').submit();
        }
    }

    function disableInputs(row){
        var from_bus = row.find('.from_bus'); // get the other select in the same row
        var from_shift = row.find('.from_shift'); // get the other select in the same row
        var from_stop = row.find('.from_stop'); // get the other select in the same row
        var to_bus = row.find('.to_bus'); // get the other select in the same row
        var to_shift = row.find('.to_shift'); // get the other select in the same row
        var to_stop = row.find('.to_stop'); // get the other select in the same row
        var distance = row.find('.distance'); // get the other select in the same row
        var distance_amount = row.find('.distance_amount'); // get the other select in the same row
        var start_date = row.find('.start_date'); // get the other select in the same row
        var end_date = row.find('.end_date'); // get the other select in the same row

        from_bus.prop('disabled', function (i, v) {
            return !v;
        });
        from_shift.prop('disabled', function (i, v) {
            return !v;
        });
        from_stop.prop('disabled', function (i, v) {
            return !v;
        });
        to_bus.prop('disabled', function (i, v) {
            return !v;
        });
        to_shift.prop('disabled', function (i, v) {
            return !v;
        });
        to_stop.prop('disabled', function (i, v) {
            return !v;
        });
        distance.prop('disabled', function (i, v) {
            return !v;
        });
        distance_amount.prop('disabled', function (i, v) {
            return !v;
        });
        start_date.prop('disabled', function (i, v) {
            return !v;
        });
        end_date.prop('disabled', function (i, v) {
            return !v;
        });
    }

    $('form').on('submit', function(e){
        var isValid = true;
        var errors = [];

        $('.ckbox1:checked').each(function(){
            var row = $(this).closest('tr');
            var startDate = row.find('.start_date').val();
            var endDate = row.find('.end_date').val();
/*
            if(!startDate){
                isValid = false;
                errors.push('Start Date is required.');
                return;
            }
*/
            if(endDate && endDate < startDate){
                isValid = false;
                errors.push('End Date must be greater than or equal to Start Date.');
            }
        });

        if(!isValid){
            e.preventDefault();
            alert(errors.join('\n'));
        }
    });
</script>
@include('includes.footer')
