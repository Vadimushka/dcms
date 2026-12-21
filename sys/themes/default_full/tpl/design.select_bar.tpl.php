<div class="select_bar">
    <?php
    foreach($select AS $option){
        if (empty($option[2]))
            echo '<a class="select_item" href="'.$option[0].'">'.$option[1].'</a>';
        else
            echo '<span class="select_item active">'.$option[1].'</span>';
    }
    ?>
</div>
